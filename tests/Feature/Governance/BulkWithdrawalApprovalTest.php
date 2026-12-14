<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\ApprovalRequest;
use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Services\WalletLedgerService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Owner decision 3: bulk approve uses the same core as single approve (governance gate, ownership
 * policy, pending recheck, amount check, idempotency) and processes each item independently.
 *
 */
#[Group('bulk-approval')]
class BulkWithdrawalApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Currency $currency;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['fintech.governance.large_withdrawal_threshold' => 1000]);
        $this->currency = Currency::factory()->create(['code' => 'USDT_BULK', 'type' => 'stablecoin', 'status' => 'active']);
    }

    private function userWithWallet(string $balance = '1000.00000000'): array
    {
        $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $wallet = Wallet::create([
            'user_id' => $user->id, 'currency_id' => $this->currency->id, 'balance' => $balance, 'status' => 'active',
        ]);

        return [$user, $wallet];
    }

    private function withdrawal(User $user, string $amount = '100.00000000', string $status = 'pending'): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference' => 'WD-BULK-'.Str::upper(Str::random(10)),
            'user_id' => $user->id, 'currency_id' => $this->currency->id,
            'amount' => $amount, 'fee_amount' => '0', 'net_amount' => $amount,
            'withdrawal_address' => 'TBulkAddr'.str_pad((string) ++$this->seq, 6, '0', STR_PAD_LEFT),
            'status' => $status,
        ]);
    }

    private function approvalFor(WithdrawRequest $w, ?string $amount = null): ApprovalRequest
    {
        return ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => 'LARGE_WITHDRAWAL', 'status' => 'APPROVED',
            'maker_id' => User::factory()->create(['is_admin' => true])->id,
            'payload' => ['withdrawal_id' => $w->id, 'user_id' => $w->user_id, 'amount' => $amount ?? (string) $w->amount],
            'requires_step_up' => false, 'expires_at' => Carbon::now()->addHours(24),
        ]);
    }

    private function bulk(array $ids, string $action = 'approve', ?User $admin = null)
    {
        $this->actingAs($admin ?? $this->makeAdmin(), 'sanctum');

        return $this->postJson('/api/v1/admin/withdraw-requests/bulk-action', [
            'action' => $action, 'withdrawal_ids' => $ids, 'admin_notes' => 'bulk test',
        ]);
    }

    private function byId($response): array
    {
        return collect($response->json('results'))->keyBy('id')->all();
    }

    private function debits(Wallet $w): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $w->id)->where('type', 'withdrawal')->count();
    }

    private function approvedOutbox(WithdrawRequest $w): int
    {
        return DB::table('outbox_events')->where('event_type', 'withdrawal.approved')->whereRaw('payload::text like ?', ['%'.$w->reference.'%'])->count();
    }

    private function audits(WithdrawRequest $w): int
    {
        return DB::table('activity_log')->where('subject_type', WithdrawRequest::class)->where('subject_id', $w->id)->count();
    }

    public function test_mixed_batch_is_processed_independently_with_exact_results(): void
    {
        config(['fintech.governance.enforce' => true]);

        [$okUser, $okWallet] = $this->userWithWallet();
        [$poorUser, $poorWallet] = $this->userWithWallet('10.00000000');
        [$rejUser, $rejWallet] = $this->userWithWallet();
        [$ownUser, $ownWallet] = $this->userWithWallet();
        [$govUser, $govWallet] = $this->userWithWallet('50000.00000000');
        [$otherUser, $otherWallet] = $this->userWithWallet();

        $ok = $this->withdrawal($okUser);
        $poor = $this->withdrawal($poorUser);
        $notPending = $this->withdrawal($rejUser, '100.00000000', 'rejected');
        $own = $this->withdrawal($ownUser);
        $gov = $this->withdrawal($govUser, '5000.00000000'); // above threshold, no approval request
        // Foreign ledger history for $own pointing at a different wallet -> policy denial.
        app(WalletLedgerService::class)->debit($otherWallet, '1.00000000', 'withdrawal', 'withdraw_request', $own->id, 'foreign');

        $ids = [$gov->id, $ok->id, $own->id, $notPending->id, $poor->id];
        $res = $this->bulk($ids);

        $res->assertOk();
        $r = $this->byId($res);
        $this->assertSame('approved', $r[$ok->id]['status']);
        $this->assertSame('INSUFFICIENT_FUNDS', $r[$poor->id]['code']);
        $this->assertSame('NOT_PENDING', $r[$notPending->id]['code']);
        $this->assertSame('OWNERSHIP_DENIED', $r[$own->id]['code']);
        $this->assertSame('GOVERNANCE_DENIED', $r[$gov->id]['code']);
        foreach ([$poor, $notPending, $own, $gov] as $f) {
            $this->assertSame('failed', $r[$f->id]['status']);
        }
        $res->assertJsonPath('counts', ['requested' => 5, 'approved' => 1, 'already_approved' => 0, 'rejected' => 0, 'failed' => 4, 'skipped' => 0]);
        $res->assertJsonPath('partial_failure', true);
        $res->assertJsonPath('processed_count', 1);
        $this->assertCount(4, $res->json('errors'));

        // Exact DB state.
        $this->assertSame('approved', $ok->fresh()->status);
        $this->assertSame(0, bccomp((string) $okWallet->fresh()->balance, '900', 8));
        $this->assertSame('pending', $poor->fresh()->status);
        $this->assertSame(0, bccomp((string) $poorWallet->fresh()->balance, '10', 8));
        $this->assertSame('rejected', $notPending->fresh()->status);
        $this->assertSame('pending', $own->fresh()->status);
        $this->assertSame(0, bccomp((string) $ownWallet->fresh()->balance, '1000', 8));
        $this->assertSame('pending', $gov->fresh()->status);
        $this->assertSame(0, bccomp((string) $govWallet->fresh()->balance, '50000', 8));
        $this->assertSame(1, $this->approvedOutbox($ok));
        foreach ([$poor, $notPending, $own, $gov] as $f) {
            $this->assertSame(0, $this->approvedOutbox($f));
            $this->assertSame(0, DB::table('wallet_transactions')->where('reference_type', 'withdraw_request')->where('reference_id', $f->id)->where('wallet_id', Wallet::where('user_id', $f->user_id)->value('id'))->count());
        }
    }

    public function test_every_item_failing_returns_422_with_results(): void
    {
        [$poorUser] = $this->userWithWallet('1.00000000');
        $poor = $this->withdrawal($poorUser);

        $res = $this->bulk([$poor->id]);

        $res->assertStatus(422);
        $res->assertJsonPath('results.0.code', 'INSUFFICIENT_FUNDS');
        $res->assertJsonPath('success', false);
        $res->assertJsonPath('partial_failure', false);
        $this->assertSame('pending', $poor->fresh()->status);
    }

    public function test_governance_enforce_off_does_not_require_approval_request(): void
    {
        config(['fintech.governance.enforce' => false]);
        [$user, $wallet] = $this->userWithWallet('50000.00000000');
        $w = $this->withdrawal($user, '5000.00000000');

        $this->bulk([$w->id])->assertOk()->assertJsonPath('results.0.status', 'approved');
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '45000', 8));
    }

    public function test_governance_enforce_on_passes_with_bound_approval_and_blocks_amount_mismatch(): void
    {
        config(['fintech.governance.enforce' => true]);
        [$u1, $w1] = $this->userWithWallet('50000.00000000');
        [$u2, $w2] = $this->userWithWallet('50000.00000000');
        $good = $this->withdrawal($u1, '5000.00000000');
        $bad = $this->withdrawal($u2, '5000.00000000');
        $this->approvalFor($good);
        $this->approvalFor($bad, '4999.00000000'); // amount mismatch with the withdrawal

        $res = $this->bulk([$good->id, $bad->id]);

        $res->assertOk();
        $r = $this->byId($res);
        $this->assertSame('approved', $r[$good->id]['status']);
        $this->assertSame('GOVERNANCE_DENIED', $r[$bad->id]['code']);
        $this->assertSame(0, bccomp((string) $w1->fresh()->balance, '45000', 8));
        $this->assertSame(0, bccomp((string) $w2->fresh()->balance, '50000', 8));
        $this->assertSame('pending', $bad->fresh()->status);
    }

    public function test_non_numeric_amount_item_fails_without_write(): void
    {
        [$user, $wallet] = $this->userWithWallet();
        $w = $this->withdrawal($user, '0.00000000');

        $res = $this->bulk([$w->id]);

        $res->assertStatus(422)->assertJsonPath('results.0.code', 'INVALID_AMOUNT');
        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));
    }

    public function test_self_approval_is_blocked_under_enforce_in_bulk_and_single(): void
    {
        config(['fintech.governance.enforce' => true]);
        $admin = $this->makeAdmin();
        $wallet = Wallet::create(['user_id' => $admin->id, 'currency_id' => $this->currency->id, 'balance' => '1000.00000000', 'status' => 'active']);
        $a = $this->withdrawal($admin);
        $b = $this->withdrawal($admin);

        $this->bulk([$a->id], 'approve', $admin)->assertStatus(422)->assertJsonPath('results.0.code', 'SELF_APPROVAL_DENIED');
        $this->actingAs($admin, 'sanctum');
        $this->postJson("/api/v1/admin/withdraw-requests/{$b->id}/approve", [])->assertForbidden();

        $this->assertSame('pending', $a->fresh()->status);
        $this->assertSame('pending', $b->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));

        // Behavior delta is only active under enforce.
        config(['fintech.governance.enforce' => false]);
        $this->bulk([$a->id], 'approve', $admin)->assertOk()->assertJsonPath('results.0.status', 'approved');
    }

    public function test_repeat_of_same_bulk_request_is_idempotent(): void
    {
        [$user, $wallet] = $this->userWithWallet();
        $w1 = $this->withdrawal($user, '100.00000000');
        $w2 = $this->withdrawal($user, '200.00000000');
        $admin = $this->makeAdmin();

        $first = $this->bulk([$w1->id, $w2->id], 'approve', $admin);
        $first->assertOk()->assertJsonPath('counts.approved', 2);
        $auditsAfterFirst = [$this->audits($w1), $this->audits($w2)];

        $second = $this->bulk([$w1->id, $w2->id], 'approve', $admin);
        $second->assertOk();
        $second->assertJsonPath('counts.approved', 0);
        $second->assertJsonPath('counts.already_approved', 2);
        $second->assertJsonPath('processed_count', 0);
        $second->assertJsonPath('partial_failure', false);
        $this->assertSame('already_approved', $second->json('results.0.status'));

        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '700', 8));
        $this->assertSame(2, $this->debits($wallet));
        $this->assertSame(1, $this->approvedOutbox($w1));
        $this->assertSame(1, $this->approvedOutbox($w2));
        $this->assertSame($auditsAfterFirst, [$this->audits($w1), $this->audits($w2)]);
    }

    public function test_duplicate_ids_are_deduped_and_debit_once(): void
    {
        [$user, $wallet] = $this->userWithWallet();
        $w = $this->withdrawal($user);

        $res = $this->bulk([$w->id, $w->id, $w->id]);

        $res->assertOk();
        $res->assertJsonPath('counts', ['requested' => 3, 'approved' => 1, 'already_approved' => 0, 'rejected' => 0, 'failed' => 0, 'skipped' => 2]);
        $this->assertSame(['approved', 'skipped', 'skipped'], array_column($res->json('results'), 'status'));
        $this->assertSame(1, $this->debits($wallet));
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '900', 8));
    }

    public function test_audit_entry_per_approved_item_and_none_for_failed(): void
    {
        [$user, $wallet] = $this->userWithWallet('150.00000000');
        $ok = $this->withdrawal($user, '100.00000000');
        $tooMuch = $this->withdrawal($user, '100.00000000'); // second one exceeds remaining 50
        $okAuditsBefore = $this->audits($ok);
        $failAuditsBefore = $this->audits($tooMuch);

        $res = $this->bulk([$ok->id, $tooMuch->id]);

        $res->assertOk();
        $this->assertSame($okAuditsBefore + 1, $this->audits($ok));
        $this->assertSame($failAuditsBefore, $this->audits($tooMuch));
        $this->assertSame(1, $this->approvedOutbox($ok));
        $this->assertSame(0, $this->approvedOutbox($tooMuch));
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '50', 8));
    }

    public function test_items_are_processed_in_ascending_id_order_regardless_of_request_order(): void
    {
        // Balance only covers the first (lowest id) withdrawal: ascending order decides who wins.
        [$user, $wallet] = $this->userWithWallet('150.00000000');
        $low = $this->withdrawal($user, '100.00000000');
        $high = $this->withdrawal($user, '100.00000000');

        $res = $this->bulk([$high->id, $low->id]);

        $this->assertSame([$low->id, $high->id], array_column($res->json('results'), 'id'));
        $this->assertSame('approved', $low->fresh()->status);
        $this->assertSame('pending', $high->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '50', 8));
    }

    public function test_response_contract_keeps_legacy_fields_and_adds_structured_ones(): void
    {
        [$user] = $this->userWithWallet();
        $w = $this->withdrawal($user);

        $res = $this->bulk([$w->id]);

        $res->assertOk()->assertJsonStructure([
            'success', 'message', 'processed_count', 'errors',
            'results' => [['id', 'status', 'code', 'message']],
            'counts' => ['requested', 'approved', 'already_approved', 'failed', 'skipped'],
            'partial_failure',
        ]);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('message', 'Successfully approved 1 withdrawals');
    }

    public function test_bulk_reject_is_independent_idempotent_and_refunds_when_debited(): void
    {
        [$user, $wallet] = $this->userWithWallet();
        $pending = $this->withdrawal($user, '100.00000000');
        $done = $this->withdrawal($user, '100.00000000', 'completed');
        $approved = $this->withdrawal($user, '100.00000000');
        $this->bulk([$approved->id]); // debits 100 -> 900

        $res = $this->bulk([$pending->id, $done->id, $approved->id], 'reject');
        $res->assertOk();
        $r = $this->byId($res);
        $this->assertSame('REJECTED', $r[$pending->id]['code']);
        $this->assertSame('NOT_REJECTABLE', $r[$done->id]['code']);
        $this->assertSame('REJECTED', $r[$approved->id]['code']);
        $this->assertSame('completed', $done->fresh()->status);
        $this->assertSame('rejected', $approved->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8)); // refunded once

        $again = $this->bulk([$pending->id, $approved->id], 'reject');
        $again->assertOk()->assertJsonPath('processed_count', 0);
        $this->assertSame('ALREADY_REJECTED', $again->json('results.0.code'));
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));
        $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'withdrawal.rejected')->whereRaw('payload::text like ?', ['%'.$approved->reference.'%'])->count());
    }

    public function test_controller_has_no_hold_or_reservation_references(): void
    {
        $src = (string) file_get_contents(app_path('Http/Controllers/Api/Admin/WithdrawRequestController.php'));
        // Phase 2 intentionally changed this guard: the controller now delegates to
        // WithdrawalHoldCoordinator (flag-gated, default off), so the words "reserv"/"release" are
        // allowed. It must still never touch HoldService/WalletHold or the legacy frozen/pending columns.
        $this->assertDoesNotMatchRegularExpression('/HoldService|WalletHold\b|frozen_balance|pending_balance/', $src);

        [$user, $wallet] = $this->userWithWallet();
        $w = $this->withdrawal($user);
        $this->bulk([$w->id])->assertOk();
        $fresh = $wallet->fresh();
        $this->assertSame(0, bccomp((string) $fresh->frozen_balance, '0', 8));
        $this->assertSame(0, bccomp((string) $fresh->pending_balance, '0', 8));
    }
}
