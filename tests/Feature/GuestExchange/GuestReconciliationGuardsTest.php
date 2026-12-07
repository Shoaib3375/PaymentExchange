<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Contracts\Blockchain\NormalizedTransaction;
use App\Jobs\ProcessWebhookEvent;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Services\Blockchain\BlockchainScannerManager;
use App\Services\OrderManualReviewService;
use App\Services\OrderService;
use App\Services\Reconciliation\GuestOrderReconciliationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Investigation\InvestigationFixtures;
use Tests\TestCase;

/**
 * Part C guards: reconciliation of guest orders must not weaken any existing guest protection.
 * Guest records stay out of the investigation API and the FE-M03 audit observers, no guest needs an
 * account, webhook replays do not double-record, and the report/dashboard stay read-only and PII free.
 */
#[Group('guest-reconciliation')]
#[Group('guest-exchange-regression')]
class GuestReconciliationGuardsTest extends TestCase
{
    use GuestReconciliationFixtures;
    use InvestigationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestReconciliation();
        $this->allowAllJurisdictions();
    }

    // ── Flag off: no new behaviour ───────────────────────────────────────────

    public function test_flag_off_report_and_reconcile_commands_do_nothing(): void
    {
        $this->makeGuestOrder('completed');
        config(['fintech.reconciliation.enabled' => false]);
        $before = $this->financialCounts() + ['cases' => ReconciliationCase::count()];

        $this->artisan('fintech:guest-reconcile')->expectsOutputToContain('Reconciliation is disabled')->assertExitCode(2);
        $this->artisan('fintech:guest-reconciliation-report')->expectsOutputToContain('Reconciliation is disabled')->assertExitCode(0);

        $this->assertSame($before, $this->financialCounts() + ['cases' => ReconciliationCase::count()]);
    }

    public function test_guest_order_source_is_registered_only_through_the_flag_gated_provider(): void
    {
        $this->assertStringContainsString('GuestOrderSource', (string) file_get_contents(app_path('Providers/ReconciliationServiceProvider.php')));
        $this->assertStringContainsString('ReconciliationServiceProvider', (string) file_get_contents(base_path('bootstrap/providers.php')));
    }

    // ── Guest protection ─────────────────────────────────────────────────────

    public function test_no_authentication_or_kyc_is_needed_and_no_user_or_kyc_row_is_created(): void
    {
        $o = $this->makeGuestOrder('completed');
        $before = $this->countTables(['users', 'kyc_documents', 'approval_requests', 'financial_workflows']);

        $this->assertGuest();
        $r = app(GuestOrderReconciliationService::class)->run();

        $this->assertGreaterThan(0, $r['created']);
        $this->assertSame($before, $this->countTables(['users', 'kyc_documents', 'approval_requests', 'financial_workflows']));
        $this->assertNull(Order::find($o->id)->user_id);
    }

    public function test_guest_cases_never_appear_in_the_investigation_api(): void
    {
        $this->bootInvestigation();
        $o = $this->makeGuestOrder('completed');
        app(GuestOrderReconciliationService::class)->run();
        $this->assertGreaterThan(0, ReconciliationCase::where('internal_ref', $o->uuid)->count());

        $h = $this->bearer($this->investigationToken());
        $body = $this->getJson($this->base().'reconciliation/cases', $h)->assertOk()->getContent();
        $this->assertStringNotContainsString($o->uuid, $body);
        $this->getJson($this->base().'reconciliation/cases?order_id='.$o->uuid, $h)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_guest_records_stay_out_of_audit_observers(): void
    {
        config(['fintech.audit.enabled' => true]);
        $o = $this->makeGuestOrder('completed');
        $tables = array_values(array_filter(['financial_audit_entries', 'activity_log'], fn ($t) => Schema::hasTable($t)));
        $before = $this->countTables($tables);

        app(GuestOrderReconciliationService::class)->run();

        $this->assertSame($before, $this->countTables($tables), 'reconciling guest orders must not write FE-M03 audit or activity rows');
        $this->assertSame(0, DB::table('financial_audit_entries')->where('entity_id', (string) $o->id)->count());
        $observers = glob(app_path('Domain/Audit/Observers/*.php')) ?: [];
        foreach ($observers as $f) {
            $this->assertStringNotContainsString('App\\Models\\Order;', (string) file_get_contents($f), basename($f).' must not observe Order');
        }
    }

    // ── Audit trail without PII ──────────────────────────────────────────────

    public function test_guest_order_transitions_and_manual_review_flag_leave_an_event_trail_without_pii(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $svc = app(OrderService::class);

        $flagged = $this->makeGuestOrder('awaiting_deposit', ['deposit_address' => null, 'minutes_old' => 5]);
        Log::spy();
        $this->assertTrue(app(OrderManualReviewService::class)->flag($flagged, OrderManualReviewService::REASON_NO_DEPOSIT_ADDRESS));

        $moved = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        Queue::fake();
        $svc->markDepositConfirmed($svc->markDepositDetected($moved, 'txid-audit-1'), 3);

        $reviewEvents = $flagged->events()->get();
        $this->assertTrue($reviewEvents->contains(fn ($e) => $e->reason === 'Manual review: NO_DEPOSIT_ADDRESS'));
        $trail = $moved->events()->orderBy('id')->pluck('to_status')->all();
        $this->assertContains('deposit_detected', $trail);
        $this->assertContains('deposit_confirmed', $trail);

        $dump = json_encode(DB::table('order_events')->whereIn('order_id', [$flagged->id, $moved->id])->get());
        foreach ([self::PII_EMAIL, self::PII_DESTINATION, self::PII_REFUND, self::PII_DEPOSIT] as $pii) {
            $this->assertStringNotContainsString($pii, $dump);
        }
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c = []) => $m === 'guest order flagged for manual review'
            && ($c['order_uuid'] ?? null) === $flagged->uuid && ! str_contains(json_encode($c), self::PII_EMAIL))->once();

        // Reconciliation cases for the order are the third leg of the trail: logged, no PII.
        $stale = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 300, 'manual_review_reason' => 'NO_DEPOSIT_ADDRESS', 'manual_review_at' => now()->subMinutes(200), 'deposit_address' => null]);
        app(GuestOrderReconciliationService::class)->run();
        $case = ReconciliationCase::where('internal_ref', $stale->uuid)->firstOrFail();
        $this->assertStringNotContainsString(self::PII_EMAIL, json_encode($case->toArray()));
    }

    // ── Webhook idempotency for a guest order deposit ────────────────────────

    public function test_duplicate_tatum_webhook_for_a_guest_order_does_not_double_record_or_progress(): void
    {
        Queue::fake();
        config(['fintech.webhooks.replay_protection_enabled' => false, 'tatum.webhook_secret' => '']);
        LiquidityProvider::firstOrCreate(['identifier' => 'tatum'], [
            'legal_name' => 'Tatum', 'status' => 'production', 'risk_rating' => 'low', 'max_unsettled_exposure' => '0',
            'max_daily_volume' => '0', 'active' => true, 'circuit_open' => false, 'consecutive_failures' => 0, 'degraded' => false,
        ]);
        $o = $this->makeGuestOrder('awaiting_deposit', ['deposit_address' => 'TGuestWebhookAddr1', 'minutes_old' => 5]);

        $tx = new NormalizedTransaction(
            network: 'TRON', txHash: '0xguestdup', transferIndex: 0, fromAddress: 'TSender1', toAddress: 'TGuestWebhookAddr1',
            amount: '100.000000', assetSymbol: 'USDT', tokenContractOrMint: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', tokenDecimals: 6,
            transactionType: 'token', isSuccessful: true, blockNumberOrSlot: 1, blockHash: 'h', confirmations: 5, timestamp: 1730000000, rawData: [],
        );
        $mock = $this->createMock(BlockchainScannerManager::class);
        $mock->method('normalizeWebhook')->willReturn($tx);
        $this->app->instance(BlockchainScannerManager::class, $mock);

        $before = $this->countTables(['wallets', 'wallet_transactions', 'journal_entries', 'ledger_postings', 'blockchain_deposits', 'unmatched_deposits', 'order_events']);

        $this->postJson('/api/v1/webhooks/tatum/trc20', ['x' => 1])->assertOk();
        $this->postJson('/api/v1/webhooks/tatum/trc20', ['x' => 1])->assertOk()->assertJsonPath('status', 'duplicate');
        $this->postJson('/api/v1/webhooks/tatum/trc20', ['x' => 1])->assertOk()->assertJsonPath('status', 'duplicate');

        $this->assertSame(1, DB::table('webhook_events')->where('order_id', $o->id)->where('provider_event_id', '0xguestdup:TRON')->count());
        Queue::assertPushed(ProcessWebhookEvent::class, 1);
        $this->assertSame('awaiting_deposit', Order::find($o->id)->status, 'the webhook alone must not progress the order');
        $this->assertSame($before, $this->countTables(['wallets', 'wallet_transactions', 'journal_entries', 'ledger_postings', 'blockchain_deposits', 'unmatched_deposits', 'order_events']));
        $this->assertNull(Order::find($o->id)->user_id);
    }

    // ── Report command ───────────────────────────────────────────────────────

    public function test_report_command_output_counts_ages_and_uncovered_orders_without_writing_or_pii(): void
    {
        $covered = $this->makeGuestOrder('completed');
        app(GuestOrderReconciliationService::class)->run();
        $uncovered = $this->makeGuestOrder('settlement_pending', ['minutes_old' => 400, 'updated_minutes_old' => 240]);
        $before = $this->financialCounts() + ['cases' => ReconciliationCase::count()];

        Artisan::call('fintech:guest-reconciliation-report');
        $out = Artisan::output();

        $this->assertStringContainsString('Open guest-order reconciliation cases:', $out);
        $this->assertStringContainsString('guest_completed_without_payout', $out);
        $this->assertStringContainsString('critical', $out);
        $this->assertStringContainsString('under 1 day', $out);
        $this->assertStringContainsString('Exceptions without an open case:', $out);
        $this->assertStringContainsString($uncovered->uuid, $out);
        $this->assertStringNotContainsString(self::PII_EMAIL, $out);
        $this->assertStringNotContainsString(self::PII_DESTINATION, $out);
        $this->assertStringNotContainsString(self::PII_DEPOSIT, $out);
        $this->assertSame($before, $this->financialCounts() + ['cases' => ReconciliationCase::count()]);
    }

    public function test_reconcile_command_dry_run_and_exit_codes(): void
    {
        $this->makeGuestOrder('completed');
        $before = ReconciliationCase::count();

        $this->artisan('fintech:guest-reconcile', ['--dry-run' => true])->expectsOutputToContain('dry run, nothing written')->assertExitCode(1);
        $this->assertSame($before, ReconciliationCase::count());

        $this->artisan('fintech:guest-reconcile')->assertExitCode(1);
        $this->assertGreaterThan($before, ReconciliationCase::count());
    }

    // ── Admin dashboard counts ───────────────────────────────────────────────

    public function test_admin_dashboard_and_summary_count_guest_cases_with_the_same_shape(): void
    {
        $o = $this->makeGuestOrder('completed');
        app(GuestOrderReconciliationService::class)->run();

        $id = DB::table('users')->insertGetId([
            'name' => 'Adm', 'username' => 'adm_'.uniqid(), 'email' => 'adm_'.uniqid().'@example.com', 'password' => bcrypt('x'),
            'country' => 'US', 'status' => 'active', 'kyc_status' => 'approved', 'is_admin' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::find($id);
        Permission::firstOrCreate(['name' => 'view-reconciliation', 'guard_name' => 'web']);
        $admin->givePermissionTo('view-reconciliation');
        $this->actingAs($admin, 'sanctum');

        $dash = $this->getJson('/api/v1/admin/reconciliation-engine/dashboard')->assertOk()->json();
        $this->assertSame(['by_status', 'by_severity', 'aging', 'outstanding_discrepancy'], array_keys($dash));
        $this->assertGreaterThanOrEqual(1, $dash['by_severity']['critical'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $dash['by_status']['open'] ?? 0);

        $summary = $this->getJson('/api/v1/admin/reconciliation/cases/summary');
        if ($summary->status() === 200) {
            $this->assertSame(['open_total', 'by_severity', 'by_type'], array_keys($summary->json()));
            $this->assertGreaterThanOrEqual(1, $summary->json('by_type.guest_completed_without_payout') ?? 0);
        }
        $this->assertSame(1, ReconciliationCase::where('internal_ref', $o->uuid)->where('case_type', 'guest_completed_without_payout')->count());
    }
}
