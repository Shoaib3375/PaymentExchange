<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2: REAL parallel-process tests for withdrawal holds (separate OS processes, separate DB
 * connections, real HTTP kernel). Commits real data and cleans it up in tearDown. Excluded from the
 * default suite; run by path:
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php
 *
 * The holds flags are set explicitly in the test process AND passed to each worker as test-only
 * config overrides. Nothing is enabled anywhere else.
 */
#[Group('ledger-concurrency')]
#[Group('withdrawal-holds')]
class WithdrawalHoldsConcurrencyTest extends TestCase
{
    use WithdrawalHoldsConcurrencyHarness;

    public function test_parallel_submits_reserve_only_what_fits_and_never_go_negative(): void
    {
        $this->fund('100.00000000');

        $results = $this->race(array_map(fn () => $this->submitJob('40.00000000'), range(1, 6)));

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 201, 422, 422, 422, 422], $statuses, json_encode($results));
        foreach ($results as $r) {
            if ($r['status'] === 422) {
                $this->assertSame('Insufficient balance', $r['body']['errors']['amount'][0]);
            }
        }

        $this->adoptWithdrawals();
        $this->assertCount(2, $this->withdrawalIds, 'exactly the fitting number of withdrawals exist');
        $this->assertSame(2, \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->wallet->id)->where('state', 'RESERVED')->count());
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['total'], '100', 8));
        $this->assertSame(0, bccomp($b['reserved'], '80', 8));
        $this->assertSame(0, bccomp($b['available'], '20', 8));
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8), 'submit never moves money');
        $submittedEvents = 0;
        foreach (DB::table('withdraw_requests')->whereIn('id', $this->withdrawalIds)->pluck('reference') as $ref) {
            $submittedEvents += DB::table('outbox_events')->where('event_type', 'withdrawal.submitted')->whereRaw('payload::text like ?', ['%'.$ref.'%'])->count();
        }
        $this->assertSame(2, $submittedEvents, 'one submitted event per surviving withdrawal, none for refused submits');
        $this->assertConsistent('parallel submits');
    }

    public function test_many_parallel_submits_of_small_amounts_cap_at_the_balance(): void
    {
        $this->fund('50.00000000');

        $results = $this->race(array_map(fn () => $this->submitJob('10.00000000'), range(1, 9)));

        $ok = count(array_filter($results, fn ($r) => $r['status'] === 201));
        $this->assertSame(5, $ok, json_encode($results));
        $this->assertSame(4, count(array_filter($results, fn ($r) => $r['status'] === 422)));
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], '50', 8));
        $this->assertSame(0, bccomp($b['available'], '0', 8));
        $this->assertConsistent('9 submits of 10 on 50');
    }

    public function test_submit_racing_with_approve_never_oversells_the_wallet(): void
    {
        $this->fund('100.00000000');
        $w1 = $this->submitHoldBacked('60.00000000'); // reserved 60, available 40

        $results = $this->race([
            ['action' => 'approve', 'withdrawal_id' => $w1->id],
            $this->submitJob('40.00000000'),
            $this->submitJob('40.00000000'),
        ]);

        $this->assertSame(200, $results[0]['status'], json_encode($results));
        $submits = [$results[1]['status'], $results[2]['status']];
        sort($submits);
        $this->assertSame([201, 422], $submits, 'only one 40 fits next to the 60: '.json_encode($results));

        $b = $this->reader();
        $this->assertSame(0, bccomp($b['total'], '40', 8), 'W1 debited once');
        $this->assertSame(0, bccomp($b['reserved'], '40', 8));
        $this->assertSame(0, bccomp($b['available'], '0', 8));
        $this->assertSame(1, $this->debits());
        $this->assertConsistent('submit vs approve');
    }

    public function test_submit_racing_with_reject_ends_consistent_whichever_wins(): void
    {
        $this->fund('100.00000000');
        $w1 = $this->submitHoldBacked('60.00000000');

        $results = $this->race([
            ['action' => 'reject', 'withdrawal_id' => $w1->id],
            $this->submitJob('60.00000000'),
        ]);

        $this->assertSame(200, $results[0]['status'], json_encode($results));
        $this->assertContains($results[1]['status'], [201, 422], json_encode($results));
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['total'], '100', 8));
        $this->assertSame(0, bccomp($b['reserved'], $results[1]['status'] === 201 ? '60' : '0', 8), json_encode($results));
        $this->assertSame(0, $this->debits());
        $this->assertConsistent('submit vs reject');
    }

    public function test_two_approvers_racing_on_one_hold_backed_withdrawal_settle_and_debit_once(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $hold = $this->holdFor($w->id);

        $results = $this->race(array_fill(0, 4, ['action' => 'approve', 'withdrawal_id' => $w->id]));

        $this->assertSame([200, 200, 200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertCount(1, array_filter($results, fn ($r) => empty($r['body']['already_approved'])), 'one winner');
        $this->assertSame(1, $this->debits());
        $this->assertSame(0, bccomp($this->walletBalance(), '40', 8));
        $this->assertSame('SETTLED', $this->holdFor($w->id)->state);
        $this->assertSame(1, $this->holdEvents('hold.settled', (int) $hold->id), 'exactly one settle event');
        $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'withdrawal.approved')->whereRaw('payload::text like ?', ['%'.$w->reference.'%'])->count());
        $this->assertConsistent('two approvers');
    }

    public function test_reject_racing_with_approve_has_a_single_winner_and_consistent_final_state(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $hold = $this->holdFor($w->id);

        $results = $this->race([
            ['action' => 'approve', 'withdrawal_id' => $w->id],
            ['action' => 'reject', 'withdrawal_id' => $w->id],
        ]);

        $this->assertSame(200, $results[1]['status'], 'reject always succeeds: '.json_encode($results));
        $this->assertContains($results[0]['status'], [200, 422], json_encode($results));
        $this->assertSame('rejected', DB::table('withdraw_requests')->where('id', $w->id)->value('status'));
        $approveWon = $results[0]['status'] === 200;
        $this->assertSame($approveWon ? 1 : 0, $this->debits());
        $this->assertSame($approveWon ? 'SETTLED' : 'RELEASED', $this->holdFor($w->id)->state);
        $this->assertSame($approveWon ? 1 : 0, $this->holdEvents('hold.settled', (int) $hold->id));
        $this->assertSame($approveWon ? 0 : 1, $this->holdEvents('hold.released', (int) $hold->id));
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8), 'either no debit, or debit plus one refund');
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], '0', 8));
        $this->assertConsistent('approve vs reject');
    }

    public function test_racing_bulk_rejects_release_each_hold_exactly_once(): void
    {
        $this->fund('1000.00000000');
        $ids = [];
        $holdIds = [];
        for ($i = 0; $i < 4; $i++) {
            $w = $this->submitHoldBacked('100.00000000');
            $ids[] = $w->id;
            $holdIds[] = (int) $this->holdFor($w->id)->id;
        }

        $results = $this->race([
            ['action' => 'bulk_reject', 'withdrawal_ids' => $ids],
            ['action' => 'bulk_reject', 'withdrawal_ids' => array_reverse($ids)],
            ['action' => 'bulk_reject', 'withdrawal_ids' => $ids],
        ]);

        foreach ($results as $r) {
            $this->assertSame(200, $r['status'], json_encode($r));
        }
        foreach ($holdIds as $hid) {
            $this->assertSame(1, $this->holdEvents('hold.released', $hid), "hold {$hid} released exactly once");
        }
        $this->assertSame(4, \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->wallet->id)->where('state', 'RELEASED')->count());
        $this->assertSame(0, bccomp($this->walletBalance(), '1000', 8));
        $this->assertSame(0, bccomp($this->reader()['reserved'], '0', 8));
        $this->assertConsistent('racing bulk rejects');
    }

    public function test_racing_bulk_approves_settle_each_hold_exactly_once(): void
    {
        $this->fund('1000.00000000');
        $ids = [];
        $holdIds = [];
        for ($i = 0; $i < 3; $i++) {
            $w = $this->submitHoldBacked('100.00000000');
            $ids[] = $w->id;
            $holdIds[] = (int) $this->holdFor($w->id)->id;
        }

        $results = $this->race([
            ['action' => 'bulk_approve', 'withdrawal_ids' => $ids],
            ['action' => 'bulk_approve', 'withdrawal_ids' => array_reverse($ids)],
        ]);

        foreach ($results as $r) {
            $this->assertSame(200, $r['status'], json_encode($r));
        }
        $this->assertSame(3, $this->debits());
        foreach ($holdIds as $hid) {
            $this->assertSame(1, $this->holdEvents('hold.settled', $hid));
        }
        $this->assertSame(0, bccomp($this->walletBalance(), '700', 8));
        $this->assertConsistent('racing bulk approves');
    }
}
