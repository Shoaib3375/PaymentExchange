<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Models\User;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\HoldStore;
use App\Services\Fintech\RepairWithdrawalHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 2B-1 fixtures for the real parallel-process tests of the repair and retry paths. Used together
 * with WithdrawalHoldsConcurrencyHarness (same class), whose private members it relies on.
 *
 * Approvals are created through ApprovalRequestService (maker != checker, real rows) without the
 * permission layer, so no Spatie permission rows are committed. The repair switch is enabled ONLY for the
 * worker processes (job config) and for plan() calls; nothing is enabled globally.
 */
trait Phase2b1RepairFixtures
{
    private ?User $maker = null;

    /** @var list<string> */
    private array $approvalIds = [];

    /** @return array<string,bool> */
    private function repairFlags(): array
    {
        return self::FLAGS_ON + ['fintech.wallet.withdrawal_holds.repair_enabled' => true];
    }

    /** @param array<string,mixed> $job */
    private function repairJob(array $job): array
    {
        return $job + ['config' => $this->repairFlags()];
    }

    /** A withdrawal of $amount on a $balance wallet that is approved but still has its RESERVED hold and no debit. */
    private function approvedWithActiveHold(string $balance, string $amount): WithdrawRequest
    {
        $this->fund($balance);
        $w = $this->submitHoldBacked($amount);
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);

        return $w->fresh();
    }

    /** The debit evidence the old approve path left behind (branch B). */
    private function addDebitEvidence(WithdrawRequest $w, string $amount): void
    {
        $after = bcsub($this->walletBalance(), $amount, 8);
        DB::table('wallets')->where('id', $this->wallet->id)->update(['balance' => $after]);
        DB::table('wallet_transactions')->insert([
            'wallet_id' => $this->wallet->id, 'type' => 'withdrawal', 'amount' => '-'.$amount, 'balance_after' => $after,
            'reference_type' => 'withdraw_request', 'reference_id' => $w->id, 'note' => 'fixture debit', 'created_at' => now(),
        ]);
    }

    /** @return array{0:string,1:string} [approvalId, confirmToken] of an APPROVED (not executed) HOLD_REPAIR request */
    private function approvedRepair(WithdrawRequest $w): array
    {
        $plan = app(RepairWithdrawalHold::class)->plan((int) $w->id);
        $this->assertNotSame('NONE', $plan['decision'], 'fixture must be repairable');

        $this->maker ??= $this->makeAdmin(['email' => "whc-maker-{$this->tag}@example.test"]);
        $approvals = app(ApprovalRequestService::class);
        $req = $approvals->submit('HOLD_REPAIR', (int) $this->maker->id, [
            'withdrawal_id' => (int) $w->id, 'withdrawal_reference' => $w->reference, 'reason' => 'parallel repair test',
            'hold_id' => $plan['hold_id'], 'decision' => $plan['decision'], 'confirm_token' => $plan['token'],
            'idempotency_key' => hash('sha256', 'HOLD_REPAIR|'.$w->id.'|'.$plan['token']),
        ], now()->addDay());
        $approvals->approve((string) $req->id, (int) $this->admin->id, 'parallel repair test approval');
        $this->approvalIds[] = (string) $req->id;

        return [(string) $req->id, (string) $plan['token']];
    }

    /** @return array<string,mixed> */
    private function repairJobFor(WithdrawRequest $w, string $approvalId, string $token, array $extra = []): array
    {
        return $this->repairJob(['action' => 'repair', 'withdrawal_id' => $w->id, 'approval_id' => $approvalId, 'token' => $token] + $extra);
    }

    /** @return array<string,mixed> */
    private function retryJob(WithdrawRequest $w, string $amount, array $extra = []): array
    {
        return $this->repairJob([
            'action' => 'retry_reserve', 'wallet_id' => $this->wallet->id, 'user_id' => $this->user->id,
            'asset_id' => $this->currency->id, 'amount' => $amount, 'withdrawal_id' => $w->id,
        ] + $extra);
    }

    /** Expire the withdrawal's current hold in the test process (flags are on in setUp). */
    private function expireNow(int $holdId): void
    {
        app(HoldService::class)->expire(WalletHold::findOrFail($holdId), (string) Str::uuid());
    }

    /** @return list<object> every attempt for the withdrawal, oldest first */
    private function attempts(WithdrawRequest $w): array
    {
        return HoldStore::wallet()->where('reference_type', 'withdraw_request')->where('reference_key', (string) $w->id)->orderBy('attempt')->get()->all();
    }

    private function repairCases(WithdrawRequest $w): int
    {
        return DB::table('reconciliation_cases')->where('case_type', 'hold_repair_ambiguous')->where('internal_ref', 'withdraw_request:'.$w->id)->count();
    }

    private function txCount(): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->count();
    }

    /** Removes the approval rows, cases and the maker created by these fixtures (committed data). */
    private function cleanupRepairFixtures(): void
    {
        DB::statement('SET session_replication_role = replica');
        foreach ($this->withdrawalIds as $id) {
            DB::table('reconciliation_cases')->where('internal_ref', 'withdraw_request:'.$id)->delete();
        }
        if ($this->approvalIds !== []) {
            DB::table('outbox_events')->whereRaw("payload->'entity'->>'id' in (".implode(',', array_fill(0, count($this->approvalIds), '?')).')', $this->approvalIds)->delete();
            DB::table('approval_requests')->whereIn('id', $this->approvalIds)->delete();
        }
        if ($this->maker !== null) {
            DB::table('activity_log')->where('subject_type', User::class)->where('subject_id', $this->maker->id)->delete();
            DB::table('activity_log')->where('causer_type', User::class)->where('causer_id', $this->maker->id)->delete();
            DB::table('model_has_roles')->where('model_id', $this->maker->id)->delete();
            DB::table('model_has_permissions')->where('model_id', $this->maker->id)->delete();
            DB::table('users')->where('id', $this->maker->id)->delete();
        }
        DB::statement('SET session_replication_role = origin');
    }
}
