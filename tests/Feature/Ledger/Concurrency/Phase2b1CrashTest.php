<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Services\Fintech\HoldStore;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2B-1 process-crash and rollback tests for repair, retry and expiry. A real worker process is killed
 * (SIGKILL) or made to throw right after a chosen statement ran inside its open transaction. The fault hook
 * exists only in tests/Support/withdrawal_governance_worker.php. After each fault the test proves atomicity
 * (all effects or none), no stranded hold, no half repair, no leftover idle-in-transaction backend, and that a
 * normal re-run then succeeds exactly once.
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/Phase2b1CrashTest.php
 */
#[Group('ledger-concurrency')]
#[Group('phase2b1')]
class Phase2b1CrashTest extends TestCase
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

    /** @param array<string,mixed> $r */
    private function assertFaulted(array $r, string $point, string $mode): void
    {
        $this->assertStringContainsString("FAULT_FIRED {$point} {$mode}", $r['stderr'], 'the fault point was never reached: '.json_encode($r));
        if ($mode === 'kill') {
            $this->assertTrue($r['killed'] ?? false, 'worker must have been killed: '.json_encode($r));
            $this->assertNotContains($r['exit'], [0, 1, 2], 'killed by signal, not a clean or handled exit');
        } else {
            $this->assertSame(0, $r['status'], 'the injected exception surfaces as a worker failure: '.json_encode($r));
        }
        $this->assertNoIdleInTransaction();
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function repairAFaults(): array
    {
        return [
            'kill after debit before settle' => ['after_debit', 'kill'],
            'kill after settle before commit' => ['after_settle', 'kill'],
            'throw after debit' => ['after_debit', 'throw'],
            'throw after settle' => ['after_settle', 'throw'],
        ];
    }

    #[DataProvider('repairAFaults')]
    public function test_repair_branch_a_is_atomic_when_the_worker_dies_or_fails(string $point, string $mode): void
    {
        $w = $this->approvedWithActiveHold('100.00000000', '60.00000000');
        $hold = $this->holdFor($w->id);
        [$approvalId, $token] = $this->approvedRepair($w);

        $r = $this->race([$this->repairJobFor($w, $approvalId, $token, ['fault_point' => $point, 'fault_mode' => $mode])])[0];

        $this->assertFaulted($r, $point, $mode);
        $this->assertSame(0, $this->debits(), 'the debit rolled back with the settle');
        $this->assertSame('100.00000000', $this->walletBalance());
        $this->assertSame('RESERVED', $this->attempts($w)[0]->state, 'no half repair: the hold is still the original active hold');
        $this->assertSame(0, $this->holdEvents('hold.settled', (int) $hold->id));
        $this->assertSame(0, bccomp($this->reader()['available'], '40', 8), 'funds stay reserved, nothing stranded or double counted');
        $this->assertSame('approved', DB::table('withdraw_requests')->where('id', $w->id)->value('status'));

        // A normal re-run of the same approved repair completes exactly once.
        $again = $this->race([$this->repairJobFor($w, $approvalId, $token)])[0];
        $this->assertSame('SETTLED_WITH_DEBIT', $again['body']['outcome'], json_encode($again));
        $this->assertSame(1, $this->debits());
        $this->assertSame('40.00000000', $this->walletBalance());
        $this->assertSame(1, $this->holdEvents('hold.settled', (int) $hold->id));
        $this->assertConsistent('after repair A fault '.$point.'/'.$mode);
    }

    public function test_repair_branch_b_is_atomic_when_killed_after_the_settle(): void
    {
        $w = $this->approvedWithActiveHold('100.00000000', '60.00000000');
        $this->addDebitEvidence($w, '60.00000000'); // wallet 40.00
        $hold = $this->holdFor($w->id);
        [$approvalId, $token] = $this->approvedRepair($w);

        $r = $this->race([$this->repairJobFor($w, $approvalId, $token, ['fault_point' => 'after_settle', 'fault_mode' => 'kill'])])[0];

        $this->assertFaulted($r, 'after_settle', 'kill');
        $this->assertSame('RESERVED', $this->attempts($w)[0]->state);
        $this->assertSame('40.00000000', $this->walletBalance());
        $this->assertSame(1, $this->txCount());
        $this->assertSame(0, $this->holdEvents('hold.settled', (int) $hold->id));

        $again = $this->race([$this->repairJobFor($w, $approvalId, $token)])[0];
        $this->assertSame('RECONCILED', $again['body']['outcome'], json_encode($again));
        $this->assertSame('40.00000000', $this->walletBalance(), 'branch B leaves the balance unchanged');
        $this->assertSame(1, $this->txCount());
        $this->assertConsistent('after repair B fault');
    }

    public function test_repair_branch_c_is_atomic_when_killed_after_the_case_insert(): void
    {
        $w = $this->approvedWithActiveHold('100.00000000', '60.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['amount' => '50.00000000']);
        $w = $w->fresh();
        [$approvalId, $token] = $this->approvedRepair($w);

        $r = $this->race([$this->repairJobFor($w, $approvalId, $token, ['fault_point' => 'after_case_insert', 'fault_mode' => 'kill'])])[0];

        $this->assertFaulted($r, 'after_case_insert', 'kill');
        $this->assertSame(0, $this->repairCases($w), 'the case insert rolled back with the process');
        $this->assertSame('RESERVED', $this->attempts($w)[0]->state);
        $this->assertSame('100.00000000', $this->walletBalance());
        $this->assertSame(0, $this->txCount());

        $again = $this->race([$this->repairJobFor($w, $approvalId, $token)])[0];
        $this->assertSame('CASE_CREATED', $again['body']['outcome'], json_encode($again));
        $this->assertSame(1, $this->repairCases($w));
        $this->assertSame('100.00000000', $this->walletBalance());
    }

    public function test_a_retry_attempt_is_atomic_when_killed_after_the_reserve(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $h1 = $this->holdFor($w->id);
        $this->expireNow((int) $h1->id);

        $r = $this->race([$this->retryJob($w, '60.00000000', ['fault_point' => 'after_reserve', 'fault_mode' => 'kill'])])[0];

        $this->assertFaulted($r, 'after_reserve', 'kill');
        $attempts = $this->attempts($w);
        $this->assertCount(1, $attempts, 'the new attempt row rolled back');
        $this->assertSame('EXPIRED', $attempts[0]->state, 'the expired row was not touched and not reactivated');
        $this->assertSame(0, bccomp($this->reader()['reserved'], '0', 8), 'no stranded reservation');
        $this->assertSame(0, bccomp($this->reader()['available'], '100', 8));

        $again = $this->race([$this->retryJob($w, '60.00000000')])[0];
        $this->assertSame(201, $again['status'], json_encode($again));
        $this->assertSame(2, $again['body']['attempt']);
        $this->assertCount(2, $this->attempts($w));
        $this->assertSame(0, bccomp($this->reader()['reserved'], '60', 8));
    }

    public function test_expiry_is_atomic_when_killed_after_the_state_update(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');
        $h1 = $this->holdFor($w->id);
        HoldStore::wallet()->where('id', $h1->id)->update(['expires_at' => now()->subMinute()]);

        $r = $this->race([$this->repairJob(['action' => 'expire_hold', 'hold_id' => $h1->id, 'fault_point' => 'after_expire', 'fault_mode' => 'kill'])])[0];

        $this->assertFaulted($r, 'after_expire', 'kill');
        $this->assertSame('RESERVED', $this->attempts($w)[0]->state, 'the expiry update rolled back');
        $this->assertSame(0, $this->holdEvents('hold.expired', (int) $h1->id), 'no expiry event without the state change');
        $this->assertSame(0, bccomp($this->reader()['reserved'], '60', 8), 'funds stay reserved until a complete expiry');

        $again = $this->race([$this->repairJob(['action' => 'expire_hold', 'hold_id' => $h1->id])])[0];
        $this->assertSame(200, $again['status'], json_encode($again));
        $this->assertSame('EXPIRED', $this->attempts($w)[0]->state);
        $this->assertSame(1, $this->holdEvents('hold.expired', (int) $h1->id));
        $this->assertSame(0, bccomp($this->reader()['reserved'], '0', 8));
    }
}
