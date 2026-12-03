<?php

declare(strict_types=1);

namespace Tests\Unit\Reconciliation;

use App\Services\Reconciliation\SeverityClassifier;
use PHPUnit\Framework\TestCase;

class SeverityClassifierTest extends TestCase
{
    private function config(array $override = []): array
    {
        return array_replace_recursive([
            'default'      => 'medium',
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

    public function test_default_stays_medium_when_no_rule_applies(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('medium', $c->classify('SOMETHING_NEW'));
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '0.50000000', 'USDT'));
        $this->assertSame('medium', (new SeverityClassifier([]))->classify('AMOUNT_MISMATCH', '999999'));
    }

    public function test_case_type_rules(): void
    {
        $c = new SeverityClassifier($this->config());

        $this->assertSame('high', $c->classify('DUPLICATE_DETECTED'));
        $this->assertSame('critical', $c->classify('wallet_ledger_drift'));
    }

    public function test_amount_thresholds_use_bcmath_on_absolute_value_at_boundaries(): void
    {
        $c = new SeverityClassifier($this->config());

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

        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '5000'));
        $this->assertSame('medium', $c->classify('AMOUNT_MISMATCH', '1e9'));
    }
}
