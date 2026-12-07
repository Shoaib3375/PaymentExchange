<?php

declare(strict_types=1);

namespace Tests\Unit\Reconciliation;

use App\Services\Reconciliation\SeverityClassifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class SeverityClassifierTest extends TestCase
{
    private function config(array $override = []): array
    {
        return array_replace_recursive([
            'default'      => 'high',
            'by_case_type' => [
                'MISSING_INTERNAL'    => 'medium',
                'AMOUNT_MISMATCH'     => 'medium',
                'DUPLICATE_DETECTED'  => 'high',
                'DELAYED_SETTLEMENT'  => 'low',
                'wallet_ledger_drift' => 'critical',
            ],
            'by_run_type'        => ['WALLET_BALANCE' => 'high'],
            'amount_thresholds'  => [
                'default' => ['high' => '1000', 'critical' => '10000'],
                'assets'  => ['BTC' => ['high' => '0.5', 'critical' => '2']],
            ],
            'delayed_settlement' => ['medium_after_minutes' => 60],
        ], $override);
    }

    /** Resolver that treats USDT as 1:1 USD and refuses every other asset. */
    private function usdtOnly(): \Closure
    {
        return fn (string $a): array => $a === 'USDT'
            ? ['ok' => true, 'rate' => '1.00000000', 'source' => 'currencies.conversion_rate', 'timestamp' => '2026-01-01T00:00:00+00:00', 'reason' => null]
            : ['ok' => false, 'rate' => null, 'source' => null, 'timestamp' => null, 'reason' => 'not_usd_pegged'];
    }

    private function rateOf(string $rate): \Closure
    {
        return fn (string $a): array => ['ok' => true, 'rate' => $rate, 'source' => 'test', 'timestamp' => 't', 'reason' => null];
    }

    public function test_default_is_high_for_unspecified_case_types(): void
    {
        // CHANGED (Phase 1b D3): was test_default_stays_medium_when_no_rule_applies. Default is now high.
        $c = new SeverityClassifier($this->config(), $this->usdtOnly());
        $this->assertSame('high', $c->classify('SOMETHING_NEW'));
        // Explicit by_case_type rules still win over the default.
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '0.50000000', 'USDT'));
        // Missing or invalid configured default falls back to high (was medium).
        $this->assertSame('high', (new SeverityClassifier([]))->classify('AMOUNT_MISMATCH', '999999'));
        $this->assertSame('high', (new SeverityClassifier(['default' => 'bogus']))->classify('X'));
        // A valid configured default is honoured (env override path).
        $this->assertSame('low', (new SeverityClassifier(['default' => 'low']))->classify('X'));
    }

    public function test_wallet_and_ledger_run_types_are_hard_floored_at_high(): void
    {
        $lowering = ['by_run_type' => ['WALLET_BALANCE' => 'low', 'LEDGER_INTEGRITY' => 'medium'], 'default' => 'low', 'by_case_type' => ['X' => 'low']];
        foreach ([$lowering, ['default' => 'low'], []] as $cfg) {
            $c = new SeverityClassifier($cfg);
            $this->assertSame('high', $c->classify('X', null, null, null, 'WALLET_BALANCE'));
            $this->assertSame('high', $c->classify('X', null, null, null, 'LEDGER_INTEGRITY'));
        }
        // Config can raise the floor.
        $raised = new SeverityClassifier(['by_run_type' => ['WALLET_BALANCE' => 'critical']]);
        $this->assertSame('critical', $raised->classify('X', null, null, null, 'WALLET_BALANCE'));
        // Other run types are not floored.
        $this->assertSame('low', (new SeverityClassifier(['default' => 'low']))->classify('X', null, null, null, 'BLOCKCHAIN_DEPOSIT'));
    }

    public function test_unnormalized_fail_safe_cap_still_holds_with_high_default(): void
    {
        // high is never bumped to critical by the fail-safe path, even with default=high.
        $c = new SeverityClassifier($this->config());
        $this->assertSame('high', $c->classify('SOMETHING_NEW', '5000', 'ZZZ'));
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '5000', 'ZZZ')); // medium -> high
    }

    public function test_asset_threshold_override_beats_default_and_usd_path(): void
    {
        $c = new SeverityClassifier($this->config(['asset_thresholds' => ['EURC' => ['high' => '900', 'critical' => '9000']]]), $this->usdtOnly());
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '899', 'EURC'));
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '900', 'EURC'));
        $this->assertSame('critical', $c->classify('AMOUNT_MISMATCH', '9000', 'EURC'));
    }
    public function test_case_type_rules(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('high', $c->classify('DUPLICATE_DETECTED'));
        $this->assertSame('critical', $c->classify('wallet_ledger_drift'));
    }

    public function test_amount_thresholds_use_bcmath_on_absolute_value_at_boundaries(): void
    {
        $c = new SeverityClassifier($this->config(), $this->usdtOnly());

        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '999.99999999', 'USDT'));
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '1000.00000000', 'USDT'));
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '9999.99999999', 'USDT'));
        $this->assertSame('critical', $c->classify('AMOUNT_MISMATCH', '10000', 'USDT'));
        $this->assertSame('critical', $c->classify('AMOUNT_MISMATCH', '-25000.5', 'USDT'));
    }

    public function test_per_asset_thresholds_override_default(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '0.50000000', 'BTC'));
        $this->assertSame('critical', $c->classify('AMOUNT_MISMATCH', '2.00000000', 'BTC'));
    }

    public function test_run_type_floor_never_lowers_severity(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('high', $c->classify('MISSING_INTERNAL', null, null, null, 'WALLET_BALANCE'));
        $this->assertSame('critical', $c->classify('wallet_ledger_drift', null, null, null, 'WALLET_BALANCE'));
        $this->assertSame('medium', $c->classify('MISSING_INTERNAL', null, null, null, 'BLOCKCHAIN_DEPOSIT'));
    }

    public function test_delayed_settlement_depends_on_age(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('low', $c->classify('DELAYED_SETTLEMENT', null, null, 59));
        $this->assertSame('medium', $c->classify('DELAYED_SETTLEMENT', null, null, 60));
        $this->assertSame('low', $c->classify('DELAYED_SETTLEMENT'));
    }

    public function test_invalid_config_and_amounts_fall_back_safely(): void
    {
        $c = new SeverityClassifier($this->config([
            'default'           => 'bogus',
            'by_case_type'      => ['AMOUNT_MISMATCH' => 'URGENT'],
            'amount_thresholds' => ['default' => ['high' => 'abc', 'critical' => '1e3']],
        ]));

        // CHANGED (Phase 1b D3): invalid default and invalid case-type value now fall back to high (was medium).
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '5000'));
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '1e9'));
    }

    public function test_raw_units_of_unpegged_asset_do_not_escalate_as_usd(): void
    {
        $c = new SeverityClassifier($this->config(), $this->usdtOnly());

        // 1000 units of an unknown low-value asset: no rate, so the fail-safe applies (medium -> high),
        // and it must never reach 'critical' by raw comparison.
        $d = $c->classifyDetailed('AMOUNT_MISMATCH', '10000', 'DOGE');
        $this->assertSame('high', $d['severity']);
        $this->assertSame('unnormalized_amount', $d['normalization']['reason']);
        $this->assertSame('not_usd_pegged', $d['normalization']['detail']);
        $this->assertNull($d['normalization']['normalized_amount']);
    }

    public function test_low_value_asset_with_trusted_rate_is_not_treated_as_usd(): void
    {
        // 1000 units * 0.0005 USD = 0.5 USD -> below every threshold.
        $c = new SeverityClassifier($this->config(), $this->rateOf('0.00050000'));

        $d = $c->classifyDetailed('AMOUNT_MISMATCH', '1000', 'LOWCOIN');
        $this->assertSame('medium', $d['severity']);
        $this->assertSame('usd_equivalent', $d['normalization']['method']);
        $this->assertSame(0, bccomp('0.5', $d['normalization']['normalized_amount'], 8));
    }

    public function test_1000_usdt_escalates_and_records_normalization(): void
    {
        $c = new SeverityClassifier($this->config(), $this->usdtOnly());

        $d = $c->classifyDetailed('AMOUNT_MISMATCH', '1000', 'USDT');
        $this->assertSame('high', $d['severity']);
        $this->assertSame('usd_equivalent', $d['normalization']['method']);
        $this->assertSame('currencies.conversion_rate', $d['normalization']['rate_source']);
        $this->assertSame('2026-01-01T00:00:00+00:00', $d['normalization']['rate_timestamp']);
        $this->assertSame('USD', $d['normalization']['normalized_unit']);
        $this->assertSame(0, bccomp('1000', $d['normalization']['normalized_amount'], 8));
        $this->assertIsString($d['normalization']['normalized_amount']);
    }

    public function test_asset_thresholds_take_precedence_over_usd_normalization(): void
    {
        $c = new SeverityClassifier($this->config([
            'asset_thresholds' => ['DOGE' => ['high' => '50000', 'critical' => '500000']],
        ]), $this->usdtOnly());

        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '49999.99999999', 'DOGE'));
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '50000', 'doge'));
        $this->assertSame('critical', $c->classify('AMOUNT_MISMATCH', '-500000', 'DOGE'));

        $d = $c->classifyDetailed('AMOUNT_MISMATCH', '50000', 'DOGE');
        $this->assertSame('asset_threshold', $d['normalization']['method']);
        $this->assertSame('DOGE', $d['normalization']['normalized_unit']);

        // Takes precedence even over a trusted USD rate for the same asset.
        $c2 = new SeverityClassifier($this->config([
            'asset_thresholds' => ['USDT' => ['high' => '5', 'critical' => '6']],
        ]), $this->usdtOnly());
        $this->assertSame('critical', $c2->classify('AMOUNT_MISMATCH', '6', 'USDT'));
    }

    public function test_missing_rate_fails_safe_bumps_one_level_and_logs_warning(): void
    {
        $logs   = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $c = new SeverityClassifier($this->config(), $this->usdtOnly(), $logs);

        // medium -> high, regardless of how large the raw number is.
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '999999999', 'UNKNOWN'));
        // low -> medium
        $this->assertSame('medium', $c->classify('DELAYED_SETTLEMENT', '5', 'UNKNOWN', 0));
        // high stays high (never auto-critical), critical stays critical
        $this->assertSame('high', $c->classify('DUPLICATE_DETECTED', '5', 'UNKNOWN'));
        $this->assertSame('critical', $c->classify('wallet_ledger_drift', '5', 'UNKNOWN'));
        // run-type floor is the base that gets bumped: WALLET_BALANCE floor high stays high
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '5', 'UNKNOWN', null, 'WALLET_BALANCE'));
        // no asset at all
        $d = $c->classifyDetailed('AMOUNT_MISMATCH', '5', null);
        $this->assertSame('high', $d['severity']);
        $this->assertSame('no_asset', $d['normalization']['detail']);

        $this->assertSame('warning', $logs->records[0][0]);
        $this->assertSame('reconciliation.severity.unnormalized_amount', $logs->records[0][1]);
        $this->assertSame(['asset_code', 'case_type', 'run_type', 'detail', 'severity'], array_keys($logs->records[0][2]));
    }

    public function test_no_resolver_fails_safe_and_zero_or_malformed_amounts_are_not_bumped(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '1', 'USDT'));
        $this->assertSame('no_rate_resolver', $c->classifyDetailed('AMOUNT_MISMATCH', '1', 'USDT')['normalization']['detail']);
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '0.00000000', 'USDT'));
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', 'abc', 'USDT'));
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', null, 'USDT'));
    }

    public function test_bcmath_precision_at_normalized_boundaries(): void
    {
        // 1000.00001000 * 0.99999999 = 999.99999999999999 (just below 1000) -> medium
        $c = new SeverityClassifier($this->config(), $this->rateOf('0.99999999'));
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '1000.00001000', 'X'));

        // 1000.00001001 * 0.99999999 = 1000.0000000098999... (just above 1000) -> high
        $this->assertSame('high', $c->classify('AMOUNT_MISMATCH', '1000.00001001', 'X'));

        // 10000 * 1.00000000 hits critical exactly; 9999.99999999 does not.
        $one = new SeverityClassifier($this->config(), $this->rateOf('1.00000000'));
        $this->assertSame('critical', $one->classify('AMOUNT_MISMATCH', '10000', 'X'));
        $this->assertSame('high', $one->classify('AMOUNT_MISMATCH', '9999.99999999', 'X'));

        // Result is a string with no float artefacts.
        $d = (new SeverityClassifier($this->config(), $this->rateOf('0.1')))->classifyDetailed('AMOUNT_MISMATCH', '0.2', 'X');
        $this->assertSame(0, bccomp('0.02', $d['normalization']['normalized_amount'], 16));
    }
}