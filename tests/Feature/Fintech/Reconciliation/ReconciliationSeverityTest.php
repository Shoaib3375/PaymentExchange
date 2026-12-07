<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\Currency;
use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use App\Services\Reconciliation\Sources\BlockchainDepositSource;
use App\Services\Reconciliation\Sources\LedgerSource;
use App\Services\Reconciliation\Sources\ReconciliationSourceInterface;
use App\Services\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1 hardening, item 5: ReconciliationService::run() derives severity from
 * config instead of hardcoding 'medium', so the critical outbox path is reachable.
 */
class ReconciliationSeverityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // USDT: USD-pegged stablecoin with a fresh rate, so amounts normalize to USD.
        Currency::factory()->create(['code' => 'USDT', 'type' => 'stablecoin', 'conversion_rate' => '1.00000000']);
    }

    private function fakeSource(string $name, array $records): ReconciliationSourceInterface
    {
        return new class($name, $records) implements ReconciliationSourceInterface {
            public function __construct(private string $name, private array $records) {}

            public function getName(): string
            {
                return $this->name;
            }

            public function fetch(DateRange $range, array $filters = []): array
            {
                return $this->records;
            }
        };
    }

    private function record(string $source, string $ref, string $amount, string $dir, string $asset = 'USDT'): ReconciliationRecord
    {
        return new ReconciliationRecord(
            source: $source,
            sourceRef: $ref,
            amount: $amount,
            assetCode: $asset,
            direction: $dir,
            status: 'posted',
            timestamp: now(),
        );
    }

    /** Runs BLOCKCHAIN_DEPOSIT (no run-type floor) with one ledger and one external record that cannot match. */
    private function runWithAmounts(string $ledgerAmount, string $externalAmount, string $asset = 'USDT'): void
    {
        Config::set('fintech.reconciliation.enabled', true);

        $this->app->instance(LedgerSource::class, $this->fakeSource('ledger', [
            $this->record('ledger', 'ledger_posting:sev1', $ledgerAmount, 'CR', $asset),
        ]));
        $this->app->instance(BlockchainDepositSource::class, $this->fakeSource('blockchain_deposit', [
            $this->record('blockchain_deposit', 'deposit:sev1', $externalAmount, 'CR', $asset),
        ]));

        app(ReconciliationService::class)->run('BLOCKCHAIN_DEPOSIT', now()->subDay(), now(), 'system');
    }

    private function criticalEventCount(): int
    {
        return DB::table('outbox_events')->where('event_type', 'reconciliation.case.critical')->count();
    }

    public function test_small_discrepancies_keep_default_medium_and_emit_no_critical_event(): void
    {
        $this->runWithAmounts('5.00000000', '3.00000000');

        $severities = DB::table('reconciliation_cases')->pluck('severity')->unique()->values()->all();
        $this->assertSame(['medium'], $severities);
        $this->assertSame(0, $this->criticalEventCount());
    }

    public function test_large_discrepancy_is_high_and_huge_is_critical(): void
    {
        $this->runWithAmounts('1500.00000000', '3.00000000');

        $this->assertSame('high', DB::table('reconciliation_cases')->where('internal_ref', 'ledger_posting:sev1')->value('severity'));
        $this->assertSame('medium', DB::table('reconciliation_cases')->where('external_ref', 'deposit:sev1')->value('severity'));
        $this->assertSame(0, $this->criticalEventCount());
    }

    public function test_critical_case_from_matcher_run_emits_critical_outbox_event(): void
    {
        $this->runWithAmounts('25000.00000000', '3.00000000');

        $case = DB::table('reconciliation_cases')->where('internal_ref', 'ledger_posting:sev1')->first();
        $this->assertNotNull($case);
        $this->assertSame('critical', $case->severity);
        $this->assertSame('USDT', $case->asset_code);
        $this->assertSame(0, bccomp('25000', (string) $case->difference_amount, 8));
        $this->assertSame('open', $case->status);

        $this->assertSame(1, $this->criticalEventCount());
        $event = DB::table('outbox_events')->where('event_type', 'reconciliation.case.critical')->first();
        $payload = is_string($event->payload) ? json_decode($event->payload, true) : (array) $event->payload;
        $this->assertSame('critical', $payload['severity']);
        $this->assertSame($case->uuid, $payload['case_id']);
        $this->assertSame('USDT', $payload['asset_code']);
    }

    public function test_run_type_floor_applies_to_ledger_integrity_runs(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $this->app->instance(LedgerSource::class, $this->fakeSource('ledger', [
            $this->record('ledger', 'ledger_posting:floor1', '1.00000000', 'CR'),
        ]));
        $this->app->instance(\App\Services\Reconciliation\Sources\WebhookEventSource::class, $this->fakeSource('webhook_event', [
            $this->record('webhook_event', 'webhook:floor1', '2.00000000', 'CR'),
        ]));

        app(ReconciliationService::class)->run('LEDGER_INTEGRITY', now()->subDay(), now(), 'system');

        $this->assertSame(
            ['high'],
            DB::table('reconciliation_cases')->pluck('severity')->unique()->values()->all(),
        );
    }

    public function test_matcher_run_never_modifies_wallet_balances(): void
    {
        $before = DB::table('wallets')->selectRaw('COALESCE(SUM(balance),0) AS s, COUNT(*) AS c')->first();

        $this->runWithAmounts('25000.00000000', '3.00000000');

        $after = DB::table('wallets')->selectRaw('COALESCE(SUM(balance),0) AS s, COUNT(*) AS c')->first();
        $this->assertEquals($before, $after);
    }

    private function evidenceOf(string $internalRef): array
    {
        $raw = DB::table('reconciliation_cases')->where('internal_ref', $internalRef)->value('evidence');
        $v   = is_string($raw) ? json_decode($raw, true) : $raw;

        // Existing storage quirk: the service json_encodes before the array cast, so the column holds a JSON string.
        return is_string($v) ? json_decode($v, true) : (array) $v;
    }

    public function test_usdt_case_stores_usd_normalization_in_evidence(): void
    {
        $this->runWithAmounts('1500.00000000', '3.00000000');

        $evidence = $this->evidenceOf('ledger_posting:sev1');
        $n        = $evidence['severity_normalization'];
        $this->assertSame('usd_equivalent', $n['method']);
        $this->assertSame('currencies.conversion_rate', $n['rate_source']);
        $this->assertNotEmpty($n['rate_timestamp']);
        $this->assertSame('USD', $n['normalized_unit']);
        $this->assertSame(0, bccomp('1500', (string) $n['normalized_amount'], 8));
        // Original evidence entries stay at the top level (list positions 0..n); no nesting.
        $this->assertArrayNotHasKey('match_evidence', $evidence);
        $this->assertArrayHasKey(0, $evidence);
    }

    public function test_raw_1000_units_of_unpegged_asset_does_not_escalate_as_1000_usd(): void
    {
        Currency::factory()->create(['code' => 'LOWC', 'type' => 'crypto', 'conversion_rate' => '0.00050000']);

        $this->runWithAmounts('10000.00000000', '1.00000000', 'LOWC');

        // Fail-safe only: medium -> high. Never 'critical' from raw 10000 units, no critical outbox event.
        $this->assertSame('high', DB::table('reconciliation_cases')->where('internal_ref', 'ledger_posting:sev1')->value('severity'));
        $this->assertSame(0, $this->criticalEventCount());

        $n = $this->evidenceOf('ledger_posting:sev1')['severity_normalization'];
        $this->assertSame('unnormalized_amount', $n['reason']);
        $this->assertSame('not_usd_pegged', $n['detail']);
    }

    public function test_stale_rate_fails_safe(): void
    {
        Currency::query()->where('code', 'USDT')->update(['rate_updated_at' => now()->subDays(60)]);

        $this->runWithAmounts('5.00000000', '3.00000000');

        $this->assertSame('high', DB::table('reconciliation_cases')->where('internal_ref', 'ledger_posting:sev1')->value('severity'));
        $this->assertSame('rate_stale', $this->evidenceOf('ledger_posting:sev1')['severity_normalization']['detail']);
    }

    public function test_asset_threshold_config_applies_end_to_end(): void
    {
        Config::set('fintech.reconciliation.severity.asset_thresholds', ['LOWC' => ['high' => '5000', 'critical' => '50000']]);
        Currency::factory()->create(['code' => 'LOWC', 'type' => 'crypto', 'conversion_rate' => '0.00050000']);

        $this->runWithAmounts('60000.00000000', '1.00000000', 'LOWC');

        $this->assertSame('critical', DB::table('reconciliation_cases')->where('internal_ref', 'ledger_posting:sev1')->value('severity'));
        $this->assertSame('asset_threshold', $this->evidenceOf('ledger_posting:sev1')['severity_normalization']['method']);
    }
}