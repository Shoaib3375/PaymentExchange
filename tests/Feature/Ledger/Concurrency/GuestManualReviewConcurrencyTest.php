<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Domain\GuestReview\GuestManualReviewWorkflowService;
use App\Models\Currency;
use App\Models\Network;
use App\Models\Order;
use App\Models\Quote;
use App\Models\ReconciliationCase;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Guest manual-review refund/approval transitions under genuinely parallel requests (separate OS processes,
 * separate DB connections). Commits real data and removes it again in tearDown.
 *
 * Excluded from the default suite the same way the other committed-data tests are: it lives in
 * tests/Feature/Ledger/Concurrency, which phpunit.xml already excludes (phpunit.xml is not edited). Run by path:
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/GuestManualReviewConcurrencyTest.php
 */
#[Group('ledger-concurrency')]
#[Group('guest-manual-review-ops')]
class GuestManualReviewConcurrencyTest extends TestCase
{
    private string $tag;

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $orderIds = [];

    /** @var list<string> */
    private array $orderUuids = [];

    private array $quoteIds = [];

    private ?Currency $sell = null;

    private ?Currency $buy = null;

    private ?Network $net = null;

    private array $rolesBefore = [];

    private array $permissionsBefore = [];

    private bool $flagWasSet = false;

    /** This class commits data so worker processes can see it. */
    public function beginDatabaseTransaction(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = strtoupper(bin2hex(random_bytes(3)));
        config(['fintech.guest.manual_review.enabled' => true]);

        $this->rolesBefore = DB::table('roles')->pluck('id')->all();
        $this->permissionsBefore = DB::table('permissions')->pluck('id')->all();
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->sell = Currency::factory()->create(['code' => 'GA'.$this->tag, 'type' => 'stablecoin', 'status' => 'active']);
        $this->buy = Currency::factory()->create(['code' => 'GB'.$this->tag, 'type' => 'stablecoin', 'status' => 'active']);
        $this->net = Network::factory()->create(['identifier' => 'GR'.substr($this->tag, 0, 4), 'name' => 'Conc net '.$this->tag]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET session_replication_role = replica'); // lets the cleanup bypass the append-only triggers
        $caseIds = DB::table('guest_review_cases')->whereIn('order_uuid', $this->orderUuids)->pluck('id')->all();
        DB::table('guest_review_audit_entries')->whereIn('case_id', $caseIds)->delete();
        DB::table('guest_review_audit_entries')->whereIn('order_uuid', $this->orderUuids)->delete();
        DB::table('guest_review_sla_markers')->whereIn('case_id', $caseIds)->delete();
        DB::table('guest_review_transitions')->whereIn('case_id', $caseIds)->delete();
        DB::table('guest_review_cases')->whereIn('id', $caseIds)->delete();
        DB::table('reconciliation_cases')->whereIn('order_id', $this->orderIds)->delete();
        DB::table('order_events')->whereIn('order_id', $this->orderIds)->delete();
        foreach ($this->orderUuids as $uuid) {
            DB::table('outbox_events')->whereRaw('payload::text like ?', ['%'.$uuid.'%'])->delete();
        }
        DB::table('orders')->whereIn('id', $this->orderIds)->delete();
        DB::table('quotes')->whereIn('id', $this->quoteIds)->delete();
        foreach ($this->userIds as $uid) {
            DB::table('activity_log')->where('causer_type', User::class)->where('causer_id', $uid)->delete();
            DB::table('activity_log')->where('subject_type', User::class)->where('subject_id', $uid)->delete();
            DB::table('model_has_roles')->where('model_id', $uid)->delete();
            DB::table('model_has_permissions')->where('model_id', $uid)->delete();
            DB::table('users')->where('id', $uid)->delete();
        }
        DB::table('currencies')->whereIn('id', array_filter([$this->sell?->id, $this->buy?->id]))->delete();
        DB::table('networks')->where('id', $this->net?->id ?? 0)->delete();

        // Reference data the seeder added only for this run.
        $newRoles = DB::table('roles')->whereNotIn('id', $this->rolesBefore ?: [0])->pluck('id')->all();
        $newPerms = DB::table('permissions')->whereNotIn('id', $this->permissionsBefore ?: [0])->pluck('id')->all();
        DB::table('role_has_permissions')->whereIn('role_id', $newRoles)->orWhereIn('permission_id', $newPerms)->delete();
        DB::table('model_has_roles')->whereIn('role_id', $newRoles)->delete();
        DB::table('roles')->whereIn('id', $newRoles)->delete();
        DB::table('permissions')->whereIn('id', $newPerms)->delete();
        DB::statement('SET session_replication_role = origin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // No orphan rows: nothing of this run remains.
        $left = [
            DB::table('guest_review_cases')->whereIn('order_uuid', $this->orderUuids)->count(),
            DB::table('guest_review_transitions')->whereIn('order_uuid', $this->orderUuids)->count(),
            DB::table('guest_review_audit_entries')->whereIn('order_uuid', $this->orderUuids)->count(),
            DB::table('reconciliation_cases')->whereIn('order_id', $this->orderIds)->count(),
            DB::table('orders')->whereIn('id', $this->orderIds)->count(),
            DB::table('users')->whereIn('id', $this->userIds)->count(),
            count(array_diff(DB::table('roles')->pluck('id')->all(), $this->rolesBefore)),
            count(array_diff(DB::table('permissions')->pluck('id')->all(), $this->permissionsBefore)),
        ];
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0], $left, 'orphan rows left after cleanup');

        parent::tearDown();
    }

    private function user(string $role): User
    {
        $u = User::factory()->create(['email' => 'gr-conc-'.Str::random(8).'@example.test', 'is_admin' => true, 'status' => 'active']);
        $u->assignRole($role);
        $this->userIds[] = $u->id;
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $u->fresh();
    }

    private function approvedOrRecommendedCase(bool $approve): string
    {
        $quote = Quote::create([
            'uuid' => (string) Str::uuid(), 'user_id' => null, 'sell_currency_id' => $this->sell->id, 'buy_currency_id' => $this->buy->id,
            'sell_network_id' => $this->net->id, 'buy_network_id' => $this->net->id, 'sell_amount' => '100.000000',
            'buy_amount' => '99.500000', 'fee_amount' => '0.500000', 'fee_percent' => '0.5000', 'rate' => '0.99500000',
            'provider_quote_id' => 'Q-'.uniqid(), 'status' => 'accepted', 'expires_at' => now()->addMinutes(30),
        ]);
        $this->quoteIds[] = $quote->id;
        $order = Order::create([
            'uuid' => (string) Str::uuid(), 'user_id' => null, 'quote_id' => $quote->id,
            'sell_currency_id' => $this->sell->id, 'buy_currency_id' => $this->buy->id,
            'sell_network_id' => $this->net->id, 'buy_network_id' => $this->net->id,
            'sell_amount' => '100.000000', 'buy_amount' => '99.500000', 'fee_amount' => '0.500000', 'rate' => '0.99500000',
            'deposit_address' => null, 'destination_address' => 'TConcDest'.$this->tag, 'risk_status' => 'cleared',
            'status' => 'awaiting_deposit', 'idempotency_key' => (string) Str::uuid(), 'provider_execution_id' => null,
        ]);
        $this->orderIds[] = $order->id;
        $this->orderUuids[] = $order->uuid;
        DB::table('orders')->where('id', $order->id)->update(['manual_review_reason' => 'NO_DEPOSIT_ADDRESS', 'manual_review_at' => now()]);

        $svc = app(GuestManualReviewWorkflowService::class);
        $case = $svc->open($order->fresh(), 'NO_DEPOSIT_ADDRESS');
        $ops = $this->user('operations_reviewer');
        $svc->perform('review', $case->uuid, $ops);
        $svc->perform('recommend_refund', $case->uuid, $ops, [
            'asset' => 'USDT', 'network' => 'TRON', 'amount' => '10.5', 'destination' => 'TConcRefundDestination1', 'reason_code' => 'LATE_DEPOSIT',
        ]);
        if ($approve) {
            $svc->perform('approve_refund', $case->uuid, $this->user('finance_approver'), ['reason_code' => 'APPROVED_OK']);
        }

        return $case->uuid;
    }

    /**
     * @param  list<array{slug: string, user_id: int, body?: array}>  $jobs
     * @return list<array<string, mixed>>
     */
    private function race(string $caseUuid, array $jobs): array
    {
        $startAt = microtime(true) + 4.0;
        $script = base_path('tests/Support/guest_review_worker.php');
        $running = [];
        foreach ($jobs as $job) {
            $job += ['case_uuid' => $caseUuid, 'start_at' => $startAt];
            $cmd = 'php '.escapeshellarg($script).' '.escapeshellarg(base_path('vendor/autoload.php')).' '.escapeshellarg(json_encode($job));
            $running[] = [proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
        }
        $out = [];
        foreach ($running as [$proc, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $decoded = json_decode($stdout, true);
            $this->assertIsArray($decoded, "worker produced no JSON. stdout={$stdout} stderr={$stderr}");
            $out[] = $decoded;
        }

        return $out;
    }

    private function caseId(string $uuid): int
    {
        return (int) DB::table('guest_review_cases')->where('uuid', $uuid)->value('id');
    }

    /** The case's transitions form one unbroken chain: each from_state is the previous to_state. */
    private function assertUnbrokenChain(string $uuid): array
    {
        $rows = DB::table('guest_review_transitions')->where('case_id', $this->caseId($uuid))->orderBy('id')->get();
        $prev = null;
        foreach ($rows as $r) {
            $this->assertSame($prev, $r->from_state, 'transition chain must be unbroken');
            $prev = $r->to_state;
        }
        $this->assertSame($prev, DB::table('guest_review_cases')->where('uuid', $uuid)->value('state'), 'case state is the last transition');

        return $rows->pluck('to_state')->all();
    }

    public function test_two_approvers_racing_approve_exactly_once(): void
    {
        $uuid = $this->approvedOrRecommendedCase(approve: false);
        $f1 = $this->user('finance_approver');
        $f2 = $this->user('finance_approver');

        $res = $this->race($uuid, [
            ['slug' => 'approve-refund', 'user_id' => $f1->id, 'body' => ['reason_code' => 'APPROVED_OK']],
            ['slug' => 'approve-refund', 'user_id' => $f2->id, 'body' => ['reason_code' => 'APPROVED_OK']],
        ]);

        $this->assertSame([200, 200], array_column($res, 'status'), json_encode($res));
        $changed = array_filter($res, fn ($r) => $r['body']['unchanged'] === false);
        $this->assertCount(1, $changed, 'exactly one request performed the approval; the other saw it already done');
        $this->assertSame(1, DB::table('guest_review_audit_entries')->where('case_id', $this->caseId($uuid))->where('action', 'case.approve_refund')->count());
        $this->assertSame(['pending_review', 'in_review', 'refund_recommended', 'refund_approved'], $this->assertUnbrokenChain($uuid));
        $this->assertContains((int) DB::table('guest_review_cases')->where('uuid', $uuid)->value('refund_approver_id'), [$f1->id, $f2->id]);
    }

    public function test_approve_and_reject_racing_serialize_to_a_consistent_state(): void
    {
        $uuid = $this->approvedOrRecommendedCase(approve: false);
        $f1 = $this->user('finance_approver');
        $f2 = $this->user('finance_approver');

        $res = $this->race($uuid, [
            ['slug' => 'approve-refund', 'user_id' => $f1->id, 'body' => ['reason_code' => 'APPROVED_OK']],
            ['slug' => 'reject-refund', 'user_id' => $f2->id, 'body' => ['reason_code' => 'REJECTED_NO']],
        ]);

        // Either approve ran first and the reject then revoked it (both 200), or reject ran first and the approve
        // found an invalid edge (422). It never ends approved after a rejection, and the chain is unbroken.
        $statuses = array_column($res, 'status');
        $this->assertContains($statuses, [[200, 200], [422, 200]], json_encode($res));
        $states = $this->assertUnbrokenChain($uuid);
        $this->assertSame('refund_rejected', end($states));
        $this->assertSame(1, DB::table('guest_review_audit_entries')->where('case_id', $this->caseId($uuid))->where('action', 'case.reject_refund')->count());
    }

    public function test_two_recorders_racing_record_once_and_close_the_reconciliation_case_once(): void
    {
        $uuid = $this->approvedOrRecommendedCase(approve: true);
        $r1 = $this->user('finance_approver');
        $r2 = $this->user('finance_approver');
        $body = ['tx_ref' => 'TX-CONC-'.$this->tag, 'executed_amount' => '10.5'];
        $moneyBefore = [DB::table('wallet_transactions')->count(), DB::table('blockchain_payouts')->count(), DB::table('wallets')->count()];

        $res = $this->race($uuid, [
            ['slug' => 'record-refund', 'user_id' => $r1->id, 'body' => $body],
            ['slug' => 'record-refund', 'user_id' => $r2->id, 'body' => $body],
        ]);

        $this->assertSame([200, 200], array_column($res, 'status'), json_encode($res));
        $this->assertCount(1, array_filter($res, fn ($r) => $r['body']['unchanged'] === false));
        $this->assertSame(1, DB::table('guest_review_audit_entries')->where('case_id', $this->caseId($uuid))->where('action', 'case.record_refund')->count());
        $this->assertSame('refund_recorded', DB::table('guest_review_cases')->where('uuid', $uuid)->value('state'));
        $this->assertSame(1, DB::table('guest_review_cases')->where('refund_external_tx_ref', $body['tx_ref'])->count());

        $recon = ReconciliationCase::whereIn('order_id', $this->orderIds)->get();
        $this->assertCount(1, $recon);
        $this->assertSame('resolved', $recon->first()->status);
        $this->assertSame($moneyBefore, [DB::table('wallet_transactions')->count(), DB::table('blockchain_payouts')->count(), DB::table('wallets')->count()], 'no money-side row changed');
    }

    public function test_sod_holds_under_racing_requests_from_the_recommender(): void
    {
        $uuid = $this->approvedOrRecommendedCase(approve: false);
        $caseId = $this->caseId($uuid);
        $recommender = (int) DB::table('guest_review_cases')->where('uuid', $uuid)->value('refund_recommended_by_id');
        $dual = User::find($recommender);
        $dual->assignRole('finance_approver');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $res = $this->race($uuid, [
            ['slug' => 'approve-refund', 'user_id' => $dual->id, 'body' => ['reason_code' => 'APPROVED_OK']],
            ['slug' => 'approve-refund', 'user_id' => $dual->id, 'body' => ['reason_code' => 'APPROVED_OK']],
        ]);

        $this->assertSame([403, 403], array_column($res, 'status'), json_encode($res));
        $this->assertSame('refund_recommended', DB::table('guest_review_cases')->where('id', $caseId)->value('state'));
        $this->assertSame(2, DB::table('guest_review_audit_entries')->where('case_id', $caseId)->where('action', 'sod.violation_attempt')->count());
        $this->assertUnbrokenChain($uuid);
    }
}
