<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Exceptions\ReconciliationDisabledException;
use App\Models\LiquidityProvider;
use App\Models\ReconciliationCase;
use App\Services\Fintech\HoldService;
use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\GuestOrderReconciliationService;
use App\Services\Reconciliation\Sources\GuestOrderSource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\GuestExchange\GuestReconciliationFixtures;
use Tests\TestCase;

/**
 * Part C: guest orders are first-class in reconciliation without an authenticated user_id.
 * Detection only: the service writes reconciliation_cases and nothing else.
 */
#[Group('guest-reconciliation')]
class GuestOrderReconciliationTest extends TestCase
{
    use GuestReconciliationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestReconciliation();
    }

    private function svc(): GuestOrderReconciliationService
    {
        return app(GuestOrderReconciliationService::class);
    }

    // ── Flag ─────────────────────────────────────────────────────────────────

    public function test_flag_defaults_to_false_and_run_refuses_when_off(): void
    {
        $o = $this->makeGuestOrder('completed');
        config(['fintech.reconciliation.enabled' => false]);
        $this->assertFalse(GuestOrderReconciliationService::enabled());

        try {
            $this->svc()->run();
            $this->fail('run() must refuse while fintech.reconciliation.enabled is false.');
        } catch (ReconciliationDisabledException) {
            $this->assertSame(0, ReconciliationCase::where('internal_ref', $o->uuid)->count());
        }
    }

    public function test_flag_default_in_the_shipped_config_is_off(): void
    {
        $this->assertStringContainsString("env('FINTECH_RECONCILIATION_ENABLED', false)", (string) file_get_contents(config_path('fintech.php')));
    }

    public function test_default_config_values_are_documented_defaults(): void
    {
        $this->assertSame(30, config('fintech.guest.reconciliation.deposit_not_progressed_minutes'));
        $this->assertSame(30, config('fintech.guest.reconciliation.payout_grace_minutes'));
        $this->assertSame(180, config('fintech.guest.reconciliation.stalled_order_minutes'));
        $this->assertSame(60, config('fintech.guest.reconciliation.manual_review_sla_minutes'));
        $this->assertSame(30, config('fintech.guest.reconciliation.lookback_days'));
    }

    // ── Detections: case type and severity ───────────────────────────────────

    public function test_deposit_received_but_order_not_progressed(): void
    {
        $o = $this->makeGuestOrder('awaiting_deposit');
        $this->addDeposit($o); // confirmed 100 minutes ago

        $f = $this->findingOf($o, ReconciliationCase::TYPE_GUEST_DEPOSIT_NOT_PROGRESSED);
        $this->assertNotNull($f);
        $this->assertSame('high', $f['severity']);
        $this->assertSame(0, bccomp($f['actual'], '100', 8));
    }

    public function test_recent_confirmed_deposit_is_not_flagged_yet(): void
    {
        $o = $this->makeGuestOrder('awaiting_deposit');
        $this->addDeposit($o, ['confirmed_at' => now()->subMinutes(5), 'detected_at' => now()->subMinutes(6)]);

        $this->assertSame([], $this->typesOf($o));
    }

    public function test_completed_without_payout_is_critical(): void
    {
        $o = $this->makeGuestOrder('completed');

        $f = $this->findingOf($o, ReconciliationCase::TYPE_GUEST_COMPLETED_WITHOUT_PAYOUT);
        $this->assertNotNull($f);
        $this->assertSame('critical', $f['severity']);
    }

    public function test_completed_with_unverified_payout(): void
    {
        $o = $this->makeGuestOrder('completed');
        $this->addPayout($o, ['status' => 'confirming', 'verified_at' => null]);

        $f = $this->findingOf($o, ReconciliationCase::TYPE_GUEST_PAYOUT_UNVERIFIED);
        $this->assertNotNull($f);
        $this->assertSame('high', $f['severity']);
        $this->assertNull($this->findingOf($o, ReconciliationCase::TYPE_GUEST_COMPLETED_WITHOUT_PAYOUT));
    }

    public function test_payout_pending_too_long_is_unverified(): void
    {
        $o = $this->makeGuestOrder('payout_pending', ['minutes_old' => 100, 'updated_minutes_old' => 10]);
        $this->addPayout($o, ['status' => 'pending', 'verified_at' => null, 'created_at' => now()->subMinutes(90)]);

        $this->assertContains(ReconciliationCase::TYPE_GUEST_PAYOUT_UNVERIFIED, $this->typesOf($o));
    }

    public function test_payout_for_an_order_that_cannot_have_one_is_critical(): void
    {
        $o = $this->makeGuestOrder('awaiting_deposit');
        $this->addPayout($o);

        $f = $this->findingOf($o, ReconciliationCase::TYPE_GUEST_PAYOUT_WITHOUT_ORDER);
        $this->assertNotNull($f);
        $this->assertSame('critical', $f['severity']);
    }

    public function test_deposit_underpaid_creates_deposit_mismatch_with_decimal_difference(): void
    {
        $o = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o, ['status' => 'underpaid', 'received_amount' => '90.000000', 'amount_difference' => '-10.000000']);

        $f = $this->findingOf($o, ReconciliationCase::TYPE_DEPOSIT_MISMATCH);
        $this->assertNotNull($f);
        $this->assertSame('high', $f['severity']);
        $this->assertSame(0, bccomp($f['difference'], '-10', 8));
        $this->assertSame('USDT', $f['asset']);
    }

    public function test_large_deposit_difference_escalates_severity_through_the_classifier(): void
    {
        $o = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o, ['status' => 'overpaid', 'received_amount' => '20100.000000', 'expected_amount' => '100.000000', 'amount_difference' => '20000.000000']);

        $f = $this->findingOf($o, ReconciliationCase::TYPE_DEPOSIT_MISMATCH);
        $this->assertSame('critical', $f['severity']); // 20,000 USDT is above the 10,000 USD threshold
        $this->assertSame('usd_equivalent', $f['normalization']['method']);
    }

    public function test_deposit_asset_mismatch(): void
    {
        $o = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o, ['currency_code' => 'BTC', 'received_amount' => '0.500000', 'expected_amount' => '100.000000']);

        $this->assertNotNull($this->findingOf($o, 'ASSET_MISMATCH'));
    }

    public function test_deposit_network_mismatch_uses_known_aliases_only(): void
    {
        $o = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o, ['network_identifier' => 'TRON', 'status' => 'confirmed', 'confirmed_at' => now()->subMinutes(1)]);
        $this->assertNull($this->findingOf($o, ReconciliationCase::TYPE_DEPOSIT_MISMATCH), 'TRON is the webhook name of TRC20: not a mismatch');

        $o2 = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o2, ['network_identifier' => 'BSC', 'confirmed_at' => now()->subMinutes(1)]);
        $this->assertNotNull($this->findingOf($o2, ReconciliationCase::TYPE_DEPOSIT_MISMATCH));

        $o3 = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o3, ['network_identifier' => 'SOMETHING-NEW', 'confirmed_at' => now()->subMinutes(1)]);
        $this->assertNull($this->findingOf($o3, ReconciliationCase::TYPE_DEPOSIT_MISMATCH), 'unknown names are not flagged');
    }

    public function test_payout_network_amount_and_asset_mismatch(): void
    {
        $net = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addPayout($net, ['network_identifier' => 'BSC']);
        $this->assertNotNull($this->findingOf($net, ReconciliationCase::TYPE_PAYOUT_NETWORK_MISMATCH));

        $low = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addPayout($low, ['status' => 'amount_low', 'received_amount' => '50.000000']);
        $f = $this->findingOf($low, ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH);
        $this->assertNotNull($f);
        $this->assertSame(0, bccomp($f['difference'], '-49.5', 8));

        $asset = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addPayout($asset, ['currency_code' => 'BTC']);
        $this->assertNotNull($this->findingOf($asset, 'ASSET_MISMATCH'));

        $addr = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addPayout($addr, ['status' => 'mismatch']);
        $this->assertNotNull($this->findingOf($addr, ReconciliationCase::TYPE_PAYOUT_ADDRESS_MISMATCH));
    }

    public function test_pending_payout_is_not_reported_as_amount_or_network_mismatch(): void
    {
        $o = $this->makeGuestOrder('payout_pending', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addPayout($o, ['status' => 'pending', 'received_amount' => null, 'network_verified' => false, 'amount_verified' => false, 'verified_at' => null, 'created_at' => now()->subMinutes(2)]);

        $this->assertSame([], $this->typesOf($o));
    }

    public function test_duplicate_deposit_unmatched_row_and_webhook_processed_twice(): void
    {
        $multi = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addPayout($multi);
        $this->addDeposit($multi);
        $this->addDeposit($multi);
        $this->assertNotNull($this->findingOf($multi, ReconciliationCase::TYPE_DUPLICATE_DEPOSIT));

        $un = $this->makeGuestOrder('cancelled', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        foreach ([1, 2] as $_) {
            DB::table('unmatched_deposits')->insert([
                'uuid' => (string) Str::uuid(), 'order_id' => null, 'deposit_address' => $un->deposit_address, 'tx_hash' => 'SAMETX',
                'network_identifier' => 'TRON', 'received_amount' => '100', 'reason' => 'no_matching_order', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->assertContains(ReconciliationCase::TYPE_DUPLICATE_DEPOSIT, $this->typesOf($un));

        $wh = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addPayout($wh);
        $second = LiquidityProvider::create([
            'identifier' => 'tatum', 'legal_name' => 'Tatum', 'status' => 'production', 'risk_rating' => 'low',
            'max_unsettled_exposure' => '0', 'max_daily_volume' => '0', 'active' => true, 'circuit_open' => false, 'consecutive_failures' => 0,
        ]);
        foreach ([LiquidityProvider::where('identifier', 'changenow')->value('id'), $second->id] as $pid) {
            DB::table('webhook_events')->insert([
                'uuid' => (string) Str::uuid(), 'provider_id' => $pid, 'provider_event_id' => 'tx9:TRON', 'event_type' => 'deposit.incoming',
                'payload' => '{}', 'raw_body' => '{}', 'order_id' => $wh->id, 'status' => 'processed', 'processing_status' => 'PROCESSED',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $f = $this->findingOf($wh, ReconciliationCase::TYPE_DUPLICATE_DEPOSIT);
        $this->assertNotNull($f);
        $this->assertSame(['webhook_event_processed_twice'], $f['triggers']);
    }

    public function test_stalled_in_flight_order(): void
    {
        $o = $this->makeGuestOrder('settlement_pending', ['minutes_old' => 400, 'updated_minutes_old' => 240]);
        $this->assertContains(ReconciliationCase::TYPE_GUEST_ORDER_STALLED, $this->typesOf($o));

        $fresh = $this->makeGuestOrder('settlement_pending', ['minutes_old' => 400, 'updated_minutes_old' => 10]);
        $this->assertNotContains(ReconciliationCase::TYPE_GUEST_ORDER_STALLED, $this->typesOf($fresh));

        $waiting = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 4000]);
        $this->assertSame([], $this->typesOf($waiting), 'awaiting_deposit is covered by the existing alert and manual review');
    }

    public function test_manual_review_older_than_sla(): void
    {
        $old = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 300, 'manual_review_reason' => 'NO_DEPOSIT_ADDRESS', 'manual_review_at' => now()->subMinutes(120), 'deposit_address' => null]);
        $this->assertContains(ReconciliationCase::TYPE_GUEST_MANUAL_REVIEW_STALE, $this->typesOf($old));

        $new = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 30, 'manual_review_reason' => 'NO_DEPOSIT_ADDRESS', 'manual_review_at' => now()->subMinutes(10), 'deposit_address' => null]);
        $this->assertNotContains(ReconciliationCase::TYPE_GUEST_MANUAL_REVIEW_STALE, $this->typesOf($new));
    }

    public function test_sla_values_are_configurable(): void
    {
        $o = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 300, 'manual_review_reason' => 'NO_DEPOSIT_ADDRESS', 'manual_review_at' => now()->subMinutes(120), 'deposit_address' => null]);
        config(['fintech.guest.reconciliation.manual_review_sla_minutes' => 500]);

        $this->assertSame([], $this->typesOf($o));
    }

    public function test_cancelled_order_with_received_funds_needs_refund_review(): void
    {
        $o = $this->makeGuestOrder('cancelled', ['minutes_old' => 300]);
        $this->addDeposit($o, ['status' => 'detected', 'received_amount' => '100.000000']);

        $f = $this->findingOf($o, ReconciliationCase::TYPE_REFUND_REQUIRED);
        $this->assertNotNull($f);
        $this->assertSame('high', $f['severity']);
        $this->assertSame(0, bccomp($f['actual'], '100', 8));

        $unmatched = $this->makeGuestOrder('cancelled', ['minutes_old' => 300]);
        DB::table('unmatched_deposits')->insert([
            'uuid' => (string) Str::uuid(), 'order_id' => null, 'deposit_address' => $unmatched->deposit_address, 'tx_hash' => 'LATE1',
            'network_identifier' => 'TRON', 'received_amount' => '25.5', 'reason' => 'no_matching_order', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNotNull($this->findingOf($unmatched, ReconciliationCase::TYPE_REFUND_REQUIRED));

        $empty = $this->makeGuestOrder('cancelled', ['minutes_old' => 300]);
        $this->assertSame([], $this->typesOf($empty), 'a cancelled order with no funds is clean');
    }

    public function test_healthy_orders_produce_no_findings(): void
    {
        $done = $this->makeGuestOrder('completed', ['minutes_old' => 200, 'updated_minutes_old' => 100]);
        $this->addDeposit($done);
        $this->addPayout($done);
        $waiting = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 10]);

        $this->assertSame([], $this->typesOf($done));
        $this->assertSame([], $this->typesOf($waiting));
    }

    // ── Dry run, idempotency, scope ──────────────────────────────────────────

    public function test_dry_run_creates_nothing(): void
    {
        $o = $this->makeGuestOrder('completed');
        $before = ReconciliationCase::count();

        $r = $this->svc()->run(dryRun: true);

        $this->assertTrue($r['dry_run']);
        $this->assertNotEmpty($r['findings']);
        $this->assertSame(0, $r['created']);
        $this->assertSame($before, ReconciliationCase::count());
        $this->assertSame(0, ReconciliationCase::where('internal_ref', $o->uuid)->count());
    }

    public function test_run_twice_is_idempotent(): void
    {
        $o = $this->makeGuestOrder('completed');
        $this->makeGuestOrder('settlement_pending', ['minutes_old' => 400, 'updated_minutes_old' => 240]);

        $first = $this->svc()->run();
        $count = ReconciliationCase::count();
        $second = $this->svc()->run();

        $this->assertGreaterThan(0, $first['created']);
        $this->assertSame(0, $second['created']);
        $this->assertSame($first['created'], $second['existing']);
        $this->assertSame($count, ReconciliationCase::count());
        $this->assertSame(1, ReconciliationCase::where('internal_ref', $o->uuid)->where('case_type', 'guest_completed_without_payout')->count());
    }

    public function test_existing_part_b_refund_case_is_reused_not_duplicated(): void
    {
        $o = $this->makeGuestOrder('cancelled', ['minutes_old' => 300]);
        $this->addDeposit($o, ['status' => 'detected']);
        ReconciliationCase::openOrCreate($o->id, ReconciliationCase::TYPE_REFUND_REQUIRED, [
            'severity' => 'high', 'description' => 'part b', 'internal_ref' => $o->uuid, 'source_a' => 'guest_order',
        ]);

        $r = $this->svc()->run();

        $this->assertSame(0, $r['created']);
        $this->assertSame(1, ReconciliationCase::where('order_id', $o->id)->where('case_type', 'refund_required')->count());
    }

    public function test_resolved_case_allows_a_new_case_if_the_exception_persists(): void
    {
        $o = $this->makeGuestOrder('completed');
        $this->svc()->run();
        ReconciliationCase::where('internal_ref', $o->uuid)->update(['status' => 'resolved']);

        $again = $this->svc()->run();

        $this->assertGreaterThan(0, $again['created']);
    }

    public function test_guest_orders_with_null_user_id_are_included_and_user_orders_are_not(): void
    {
        $guest = $this->makeGuestOrder('completed');
        $user = $this->makeUser();
        $owned = $this->makeGuestOrder('completed', [], $user->id);

        $this->svc()->run();

        $this->assertNull($guest->user_id);
        $this->assertSame(1, ReconciliationCase::where('internal_ref', $guest->uuid)->count());
        $this->assertSame(0, ReconciliationCase::where('order_id', $owned->id)->count());
    }

    public function test_orders_outside_the_lookback_window_are_not_examined(): void
    {
        $old = $this->makeGuestOrder('completed', ['minutes_old' => 60 * 24 * 40, 'updated_minutes_old' => 60 * 24 * 40]);

        $this->assertSame([], $this->typesOf($old));
    }

    // ── Case content ─────────────────────────────────────────────────────────

    public function test_created_case_content_has_decimal_strings_references_and_no_pii(): void
    {
        $o = $this->makeGuestOrder('amount_mismatch', ['minutes_old' => 20, 'updated_minutes_old' => 5]);
        $this->addDeposit($o, ['status' => 'underpaid', 'received_amount' => '90.000000', 'amount_difference' => '-10.000000']);

        $this->svc()->run();

        $case = ReconciliationCase::where('internal_ref', $o->uuid)->where('case_type', 'deposit_mismatch')->firstOrFail();
        $this->assertSame('open', $case->status);
        $this->assertSame($o->id, $case->order_id);
        $this->assertSame('guest_order', $case->source_a);
        $this->assertSame('blockchain_deposit', $case->source_b);
        $this->assertSame('changenow', $case->provider_identifier);
        $this->assertSame($o->provider_execution_id, $case->provider_transaction_id);
        $this->assertSame('USDT', $case->asset_code);
        $this->assertMatchesRegularExpression('/^-?\d+(\.\d+)?$/', (string) $case->difference_amount);
        $this->assertSame(0, bccomp((string) $case->actual_amount, '90', 6));
        $this->assertSame("deposit_mismatch:{$o->uuid}", $case->evidence['case_key']);
        $this->assertNotNull($case->sla_due_at);
        $this->assertNotNull($case->opened_at);

        $dump = json_encode(DB::table('reconciliation_cases')->get());
        foreach ([self::PII_EMAIL, self::PII_DESTINATION, self::PII_REFUND, self::PII_DEPOSIT] as $pii) {
            $this->assertStringNotContainsString($pii, $dump);
        }
    }

    public function test_source_records_are_opaque_decimal_strings_without_pii(): void
    {
        $o = $this->makeGuestOrder('completed', ['minutes_old' => 100, 'updated_minutes_old' => 90]);
        $this->addDeposit($o);
        $this->addPayout($o);
        DB::table('unmatched_deposits')->insert([
            'uuid' => (string) Str::uuid(), 'order_id' => null, 'deposit_address' => $o->deposit_address, 'tx_hash' => 'U1',
            'network_identifier' => 'TRON', 'received_amount' => '1', 'reason' => 'no_matching_order', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $records = (new GuestOrderSource)->fetch(new DateRange(now()->subDays(2), now()->addMinute()));
        $mine = collect($records)->first(fn ($r) => $r->metadata['order_uuid'] === $o->uuid);

        $this->assertSame('guest_order', $mine->source);
        $this->assertSame('guest_order:'.$o->uuid, $mine->sourceRef);
        $this->assertIsString($mine->amount);
        $this->assertSame(0, bccomp($mine->amount, '100', 8));
        $this->assertSame(0, bccomp($mine->metadata['deposits'][0]['received_amount'], '100', 8));
        $this->assertSame(0, bccomp($mine->metadata['payouts'][0]['received_amount'], '99.5', 8));
        $this->assertSame($o->provider_execution_id, $mine->metadata['provider_execution_id']);
        $this->assertCount(1, $mine->metadata['unmatched_deposits']);

        $dump = json_encode(array_map(fn ($r) => $r->toArray(), $records));
        foreach ([self::PII_EMAIL, self::PII_DESTINATION, self::PII_REFUND, self::PII_DEPOSIT] as $pii) {
            $this->assertStringNotContainsString($pii, $dump);
        }
    }

    // ── Read-only toward money ───────────────────────────────────────────────

    public function test_run_changes_no_wallet_ledger_balance_or_order_row(): void
    {
        $o = $this->makeGuestOrder('cancelled', ['minutes_old' => 300]);
        $this->addDeposit($o, ['status' => 'detected']);
        $this->makeGuestOrder('completed');
        $user = $this->makeUser();
        DB::table('wallets')->insert(['user_id' => $user->id, 'currency_id' => $this->coins[0]->id, 'balance' => '123.45', 'created_at' => now(), 'updated_at' => now()]);

        $resolved = false;
        $this->app->resolving(HoldService::class, function () use (&$resolved) {
            $resolved = true;
        });

        $before = $this->financialCounts();
        $r = $this->svc()->run();
        $after = $this->financialCounts();

        $this->assertGreaterThan(0, $r['created']);
        $this->assertSame($before, $after);
        $this->assertFalse($resolved, 'reconciliation must never touch HoldService');
    }

    public function test_events_are_logged_without_pii(): void
    {
        $o = $this->makeGuestOrder('completed');
        Log::spy();

        $this->svc()->run();

        Log::shouldHaveReceived('critical')->withArgs(function ($message, $context = []) use ($o) {
            return $message === 'guest order reconciliation case'
                && ($context['order_uuid'] ?? null) === $o->uuid
                && ! str_contains(json_encode($context), self::PII_EMAIL);
        })->once();
    }

    // ── Migration ────────────────────────────────────────────────────────────

    public function test_database_rejects_a_second_open_guest_case_but_allows_history(): void
    {
        $o = $this->makeGuestOrder('completed');
        $row = fn (string $status) => [
            'uuid' => (string) Str::uuid(), 'order_id' => $o->id, 'case_type' => 'guest_order_stalled', 'severity' => 'high',
            'status' => $status, 'description' => 'x', 'internal_ref' => $o->uuid, 'source_a' => 'guest_order',
            'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('reconciliation_cases')->insert($row('open'));
        DB::table('reconciliation_cases')->insert($row('resolved'));
        DB::table('reconciliation_cases')->insert($row('rejected'));

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('reconciliation_cases')->insert($row('investigating'));
    }

    public function test_migration_down_refuses_while_guest_case_types_are_in_use(): void
    {
        $o = $this->makeGuestOrder('completed');
        $this->svc()->run();
        $this->assertGreaterThan(0, ReconciliationCase::where('case_type', 'guest_completed_without_payout')->count());

        $migration = require base_path('database/migrations/2027_02_02_000001_add_guest_reconciliation_case_types.php');

        try {
            $migration->down();
            $this->fail('down() must refuse while guest case types are in use.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no data was changed', $e->getMessage());
        }
        $this->assertGreaterThan(0, ReconciliationCase::where('internal_ref', $o->uuid)->count());
    }

    public function test_migration_up_is_idempotent(): void
    {
        $migration = require base_path('database/migrations/2027_02_02_000001_add_guest_reconciliation_case_types.php');
        $migration->up();
        $migration->up();

        $def = DB::selectOne("select pg_get_constraintdef(oid) as d from pg_constraint where conname = 'reconciliation_cases_case_type_check'")->d;
        foreach (['guest_deposit_not_progressed', 'guest_completed_without_payout', 'guest_payout_unverified', 'guest_payout_without_order', 'guest_order_stalled', 'guest_manual_review_stale', 'refund_required'] as $t) {
            $this->assertStringContainsString($t, $def);
        }
    }
}
