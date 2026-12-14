<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Services\Fintech\HoldStore;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2B-1: REAL parallel-process tests against the balance_holds storage (separate OS processes,
 * separate DB connections). Commits real data and cleans it up in tearDown. Run by path, sequentially:
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/Phase2b1ConcurrencyTest.php
 *
 * Covered: parallel submits (exact fit), approve racing reject, two repairs racing (one effect for each
 * branch A, B, C) and retry racing expiry. Flags are set per worker process; nothing is enabled globally.
 */
#[Group('ledger-concurrency')]
#[Group('phase2b1')]
class Phase2b1ConcurrencyTest extends TestCase
{
    use Phase2b1RepairFixtures;
    use WithdrawalHoldsConcurrencyHarness {
        tearDown as protected harnessTearDown;
    }

    protected function tearDown(): void
    {
        $this->cleanupRepairFixtures();
        $this->harnessTearDown();
    }

    public function test_parallel_submits_that_exactly_fit_reserve_exactly_the_balance(): void
    {
        $this->fund('100.00000000');

        // 7 submits of 20.00 against 100.00: exactly 5 fit, 2 are refused.
        $results = $this->race(array_map(fn () => $this->submitJob('20.00000000'), range(1, 7)));

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 201, 201, 201, 201, 422, 422], $statuses, json_encode($results));

        $this->adoptWithdrawals();
        $this->assertCount(5, $this->withdrawalIds);
        $rows = HoldStore::wallet()->where('wallet_id', $this->wallet->id)->get();
        $this->assertCount(5, $rows, 'one balance_holds row per accepted withdrawal');
        foreach ($rows as $row) {
            $this->assertSame('RESERVED', $row->state);
            $this->assertSame(1, (int) $row->attempt);
            $this->assertSame('wallet', $row->hold_kind);
        }
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], '100', 8));
        $this->assertSame(0, bccomp($b['available'], '0', 8), 'exact fit leaves available at exactly zero, never negative');
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8), 'submit never moves money');
        $this->assertConsistent('exact fit');
    }

    public function test_approve_racing_reject_has_one_winner_and_one_terminal_hold_event(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $hold = $this->holdFor($w->id);

        $results = $this->race([
            ['action' => 'approve', 'withdrawal_id' => $w->id],
            ['action' => 'reject', 'withdrawal_id' => $w->id],
        ]);

        $this->assertSame(200, $results[1]['status'], json_encode($results));
        $this->assertContains($results[0]['status'], [200, 422], json_encode($results));
        $this->assertSame('rejected', DB::table('withdraw_requests')->where('id', $w->id)->value('status'));
        $approveWon = $results[0]['status'] === 200;

        $attempts = $this->attempts($w);
        $this->assertCount(1, $attempts, 'one hold row, never a second attempt created by the race');
        $this->assertSame($approveWon ? 'SETTLED' : 'RELEASED', $attempts[0]->state);
        $this->assertSame(1, $this->holdEvents('hold.settled', (int) $hold->id) + $this->holdEvents('hold.released', (int) $hold->id), 'exactly one terminal hold event');
        $this->assertSame($approveWon ? 1 : 0, $this->debits());
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8));
        $this->assertSame(0, bccomp($this->reader()['reserved'], '0', 8));
        $this->assertConsistent('approve vs reject');
    }

    public function test_two_repairs_racing_on_branch_a_debit_and_settle_exactly_once(): void
    {
        $w = $this->approvedWithActiveHold('500.00000000', '100.00000000');
        $hold = $this->holdFor($w->id);
        [$approvalId, $token] = $this->approvedRepair($w);

        $results = $this->race([
            $this->repairJobFor($w, $approvalId, $token),
            $this->repairJobFor($w, $approvalId, $token),
            $this->repairJobFor($w, $approvalId, $token),
        ]);

        $outcomes = array_map(fn ($r) => $r['body']['outcome'] ?? ('status '.$r['status']), $results);
        sort($outcomes);
        $this->assertSame(['NOTHING_TO_DO', 'NOTHING_TO_DO', 'SETTLED_WITH_DEBIT'], $outcomes, json_encode($results));
        $this->assertSame(1, $this->debits(), 'exactly one debit');
        $this->assertSame(1, $this->txCount());
        $this->assertSame('400.00000000', $this->walletBalance());
        $this->assertSame('SETTLED', $this->attempts($w)[0]->state);
        $this->assertSame(1, $this->holdEvents('hold.settled', (int) $hold->id), 'exactly one settle event');
        $this->assertSame(0, bccomp($this->reader()['reserved'], '0', 8));
        $this->assertSame(0, $this->repairCases($w));
        $this->assertConsistent('two repairs, branch A');
    }

    public function test_two_repairs_racing_on_branch_b_reconcile_once_and_never_touch_the_wallet(): void
    {
        $w = $this->approvedWithActiveHold('500.00000000', '100.00000000');
        $this->addDebitEvidence($w, '100.00000000'); // wallet 400.00, one debit, hold still RESERVED
        $hold = $this->holdFor($w->id);
        [$approvalId, $token] = $this->approvedRepair($w);

        $results = $this->race([$this->repairJobFor($w, $approvalId, $token), $this->repairJobFor($w, $approvalId, $token)]);

        $outcomes = array_map(fn ($r) => $r['body']['outcome'] ?? ('status '.$r['status']), $results);
        sort($outcomes);
        $this->assertSame(['NOTHING_TO_DO', 'RECONCILED'], $outcomes, json_encode($results));
        $this->assertSame('400.00000000', $this->walletBalance(), 'branch B never changes the balance');
        $this->assertSame(1, $this->txCount(), 'no second debit row');
        $this->assertSame('SETTLED', $this->attempts($w)[0]->state);
        $this->assertSame(1, $this->holdEvents('hold.settled', (int) $hold->id));
        $this->assertConsistent('two repairs, branch B');
    }

    public function test_two_repairs_racing_on_branch_c_open_exactly_one_case_and_change_nothing_financial(): void
    {
        $w = $this->approvedWithActiveHold('500.00000000', '100.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['amount' => '90.00000000']); // hold 100.00 vs withdrawal 90.00
        $w = $w->fresh();
        [$approvalId, $token] = $this->approvedRepair($w);

        $results = $this->race([$this->repairJobFor($w, $approvalId, $token), $this->repairJobFor($w, $approvalId, $token), $this->repairJobFor($w, $approvalId, $token)]);

        $outcomes = array_map(fn ($r) => $r['body']['outcome'] ?? ('status '.$r['status']), $results);
        sort($outcomes);
        $this->assertSame(['CASE_CREATED', 'CASE_EXISTS', 'CASE_EXISTS'], $outcomes, json_encode($results));
        $this->assertSame(1, $this->repairCases($w), 'one open case');
        $this->assertSame('500.00000000', $this->walletBalance());
        $this->assertSame(0, $this->txCount());
        $this->assertSame('RESERVED', $this->attempts($w)[0]->state, 'the hold is untouched');
        $this->assertSame(0, $this->holdEvents('hold.settled', (int) $this->attempts($w)[0]->id));
        $this->assertSame(0, $this->holdEvents('hold.released', (int) $this->attempts($w)[0]->id), 'already-paid funds are never released');
    }

    public function test_retry_racing_expiry_never_reactivates_a_terminal_hold_and_keeps_at_most_one_active_attempt(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $h1 = $this->holdFor($w->id);
        HoldStore::wallet()->where('id', $h1->id)->update(['expires_at' => now()->subMinute()]);

        $results = $this->race([
            $this->repairJob(['action' => 'expire_hold', 'hold_id' => $h1->id]),
            $this->retryJob($w, '60.00000000'),
            $this->retryJob($w, '60.00000000'),
        ]);

        $this->assertSame(200, $results[0]['status'], 'expiry always succeeds on the original hold: '.json_encode($results));
        foreach ([1, 2] as $i) {
            $this->assertSame(201, $results[$i]['status'], json_encode($results));
        }

        $attempts = $this->attempts($w);
        $this->assertSame('EXPIRED', $attempts[0]->state, 'attempt 1 ends EXPIRED whatever the interleaving');
        $this->assertSame(1, (int) $attempts[0]->attempt);
        $this->assertSame(1, $this->holdEvents('hold.expired', (int) $h1->id), 'exactly one expiry event');
        $active = array_values(array_filter($attempts, fn ($a) => $a->state === 'RESERVED'));
        $this->assertLessThanOrEqual(1, count($active), 'at most one active attempt per reference');
        foreach ($attempts as $i => $a) {
            $this->assertSame($i + 1, (int) $a->attempt, 'attempts are contiguous and unique');
            if ($i > 0) {
                $this->assertSame('RESERVED', $a->state, 'a retry only ever creates a new RESERVED attempt (the old row is never reused)');
            }
        }
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], $active === [] ? '0' : '60', 8));
        $this->assertSame(0, bccomp($b['available'], $active === [] ? '100' : '40', 8));
        foreach ($attempts as $a) {
            $this->assertSame(1, $this->holdEvents('hold.reserved', (int) $a->id), "exactly one reserve event for attempt {$a->attempt}");
        }
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8));
    }

    public function test_concurrent_retries_after_expiry_create_exactly_one_new_attempt(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $h1 = $this->holdFor($w->id);
        $this->expireNow((int) $h1->id);

        $results = $this->race(array_map(fn () => $this->retryJob($w, '60.00000000'), range(1, 4)));

        foreach ($results as $r) {
            $this->assertSame(201, $r['status'], json_encode($results));
            $this->assertSame(2, $r['body']['attempt']);
        }
        $this->assertCount(1, array_unique(array_column(array_column($results, 'body'), 'hold_id')), 'every retry saw the same new hold');
        $attempts = $this->attempts($w);
        $this->assertCount(2, $attempts);
        $this->assertSame('EXPIRED', $attempts[0]->state);
        $this->assertSame('RESERVED', $attempts[1]->state);
        $this->assertSame(0, bccomp($this->reader()['reserved'], '60', 8));
        $this->assertSame(1, $this->holdEvents('hold.reserved', (int) $attempts[1]->id));
    }
}
