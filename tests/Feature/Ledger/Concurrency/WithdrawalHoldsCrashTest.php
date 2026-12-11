<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2 process-crash and rollback tests. A real worker process is killed (SIGKILL) or made to
 * throw right after a chosen statement ran inside its open transaction. The fault hook exists only
 * in tests/Support/withdrawal_governance_worker.php, never in production code. After each fault the
 * test proves atomicity (both effects or neither), no stranded hold, no orphan withdrawal, no
 * leftover idle-in-transaction backend, and that a normal retry then succeeds exactly once.
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/WithdrawalHoldsCrashTest.php
 */
#[Group('ledger-concurrency')]
#[Group('withdrawal-holds')]
class WithdrawalHoldsCrashTest extends TestCase
{
    use WithdrawalHoldsConcurrencyHarness;

    /** @return array<string,array{0:string,1:string}> */
    public static function submitFaults(): array
    {
        return [
            'kill after withdrawal insert' => ['after_withdrawal_insert', 'kill'],
            'kill after reserve before commit' => ['after_reserve', 'kill'],
            'throw after withdrawal insert' => ['after_withdrawal_insert', 'throw'],
            'throw after reserve' => ['after_reserve', 'throw'],
        ];
    }

    #[DataProvider('submitFaults')]
    public function test_submit_is_atomic_when_the_worker_dies_or_fails(string $point, string $mode): void
    {
        $this->fund('100.00000000');
        $before = DB::table('outbox_events')->where('event_type', 'withdrawal.submitted')->count();

        $r = $this->race([$this->submitJob('60.00000000') + ['fault_point' => $point, 'fault_mode' => $mode]])[0];

        $this->assertStringContainsString("FAULT_FIRED {$point} {$mode}", $r['stderr'], 'the fault point was never reached: '.json_encode($r));
        if ($mode === 'kill') {
            $this->assertTrue($r['killed'] ?? false, 'worker must have been killed: '.json_encode($r));
            $this->assertNotContains($r['exit'], [0, 1, 2], 'killed by signal, not a clean or handled exit');
        } else {
            $this->assertSame(500, $r['status'], json_encode($r));
        }
        $this->assertNoIdleInTransaction();
        $this->assertSame(0, WithdrawRequest::where('user_id', $this->user->id)->count(), 'no orphan withdrawal');
        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->wallet->id)->count(), 'no hold without withdrawal');
        $this->assertSame($before, DB::table('outbox_events')->where('event_type', 'withdrawal.submitted')->count());
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8));
        $this->assertSame(0, bccomp($this->reader()['available'], '100', 8));

        // Retry works and reserves exactly once.
        $this->submitHoldBacked('60.00000000');
        $this->assertSame(0, bccomp($this->reader()['reserved'], '60', 8));
        $this->assertConsistent('after submit fault '.$point.'/'.$mode);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function approveFaults(): array
    {
        return [
            'kill after debit before settle' => ['after_debit', 'kill'],
            'kill after settle before commit' => ['after_settle', 'kill'],
            'throw after debit' => ['after_debit', 'throw'],
            'throw after settle' => ['after_settle', 'throw'],
        ];
    }

    #[DataProvider('approveFaults')]
    public function test_approve_is_atomic_when_the_worker_dies_or_fails(string $point, string $mode): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');

        $r = $this->race([['action' => 'approve', 'withdrawal_id' => $w->id, 'fault_point' => $point, 'fault_mode' => $mode]])[0];

        $this->assertStringContainsString("FAULT_FIRED {$point} {$mode}", $r['stderr'], 'the fault point was never reached: '.json_encode($r));
        if ($mode === 'kill') {
            $this->assertTrue($r['killed'] ?? false, json_encode($r));
            $this->assertNotContains($r['exit'], [0, 1, 2], 'killed by signal, not a clean or handled exit');
        } else {
            $this->assertSame(500, $r['status'], json_encode($r));
        }
        $this->assertNoIdleInTransaction();
        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame('RESERVED', $this->holdFor($w->id)->state, 'no debit without settle, no settle without debit');
        $this->assertSame(0, $this->debits());
        $this->assertSame(0, bccomp($this->walletBalance(), '100', 8));
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], '60', 8));
        $this->assertSame(0, bccomp($b['available'], '40', 8));
        $this->assertSame(0, DB::table('outbox_events')->where('event_type', 'withdrawal.approved')->whereRaw('payload::text like ?', ['%'.$w->reference.'%'])->count());
        $this->assertConsistent('after approve fault '.$point.'/'.$mode);

        // A normal approve now succeeds exactly once.
        $res = $this->race([['action' => 'approve', 'withdrawal_id' => $w->id]])[0];
        $this->assertSame(200, $res['status'], json_encode($res));
        $this->assertSame(1, $this->debits());
        $this->assertSame('SETTLED', $this->holdFor($w->id)->state);
        $this->assertSame(0, bccomp($this->walletBalance(), '40', 8));
        $this->assertConsistent('approve retry after '.$point.'/'.$mode);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function rejectFaults(): array
    {
        return [
            'kill after release before status commit' => ['after_release', 'kill'],
            'throw after release' => ['after_release', 'throw'],
        ];
    }

    #[DataProvider('rejectFaults')]
    public function test_reject_is_atomic_when_the_worker_dies_or_fails(string $point, string $mode): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000');

        $r = $this->race([['action' => 'reject', 'withdrawal_id' => $w->id, 'fault_point' => $point, 'fault_mode' => $mode]])[0];

        $this->assertStringContainsString("FAULT_FIRED {$point} {$mode}", $r['stderr'], 'the fault point was never reached: '.json_encode($r));
        if ($mode === 'kill') {
            $this->assertTrue($r['killed'] ?? false, json_encode($r));
            $this->assertNotContains($r['exit'], [0, 1, 2], 'killed by signal, not a clean or handled exit');
        } else {
            $this->assertSame(500, $r['status'], json_encode($r));
        }
        $this->assertNoIdleInTransaction();
        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame('RESERVED', $this->holdFor($w->id)->state, 'release must not survive an uncommitted reject');
        $this->assertSame(0, bccomp($this->reader()['reserved'], '60', 8));
        $this->assertSame(0, DB::table('outbox_events')->where('event_type', 'withdrawal.rejected')->whereRaw('payload::text like ?', ['%'.$w->reference.'%'])->count());
        $this->assertConsistent('after reject fault');

        $res = $this->race([['action' => 'reject', 'withdrawal_id' => $w->id]])[0];
        $this->assertSame(200, $res['status'], json_encode($res));
        $this->assertSame('RELEASED', $this->holdFor($w->id)->state);
        $this->assertSame(0, bccomp($this->reader()['reserved'], '0', 8));
        $this->assertConsistent('reject retry');
    }
}
