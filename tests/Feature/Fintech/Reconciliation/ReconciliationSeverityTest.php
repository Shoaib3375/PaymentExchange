<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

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

    private function record(string $source, string $ref, string $amount, string $dir): ReconciliationRecord
    {
        return new ReconciliationRecord(
            source: $source,
            sourceRef: $ref,
            amount: $amount,
            assetCode: 'USDT',
            direction: $dir,
            status: 'posted',
            timestamp: now(),
        );
    }

    /** Runs BLOCKCHAIN_DEPOSIT (no run-type floor) with one ledger and one external record that cannot match. */
    private function runWithAmounts(string $ledgerAmount, string $externalAmount): void
    {
        Config::set('fintech.reconciliation.enabled', true);

        $this->app->instance(LedgerSource::class, $this->fakeSource('ledger', [
            $this->record('ledger', 'ledger_posting:sev1', $ledgerAmount, 'CR'),
        ]));
        $this->app->instance(BlockchainDepositSource::class, $this->fakeSource('blockchain_deposit', [
            $this->record('blockchain_deposit', 'deposit:sev1', $externalAmount, 'CR'),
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
}
