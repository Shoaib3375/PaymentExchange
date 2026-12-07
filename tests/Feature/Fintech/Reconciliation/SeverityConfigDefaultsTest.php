<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Services\Reconciliation\SeverityClassifier;
use Tests\TestCase;

/** Phase 1b decision 3: shipped severity config. */
class SeverityConfigDefaultsTest extends TestCase
{
    public function test_shipped_default_is_high_at_the_existing_key_path(): void
    {
        $this->assertSame('high', config('fintech.reconciliation.severity.default'));
        // No parallel path was introduced.
        $this->assertNull(config('fintech.governance.reconciliation.severity.default'));
    }

    public function test_shipped_thresholds_and_asset_threshold_hook(): void
    {
        $this->assertSame(['high' => '1000', 'critical' => '10000'], config('fintech.reconciliation.severity.amount_thresholds.default'));
        $this->assertIsArray(config('fintech.reconciliation.severity.asset_thresholds'));
    }

    public function test_classifier_from_shipped_config_defaults_unknown_case_types_to_high(): void
    {
        $this->assertSame('high', SeverityClassifier::fromConfig()->classify('SOMETHING_NEW'));
    }

    public function test_config_cannot_lower_wallet_or_ledger_floor(): void
    {
        config(['fintech.reconciliation.severity.by_run_type' => ['WALLET_BALANCE' => 'low', 'LEDGER_INTEGRITY' => 'low']]);
        config(['fintech.reconciliation.severity.default' => 'low']);

        $c = SeverityClassifier::fromConfig();
        $this->assertSame('high', $c->classify('SOMETHING_NEW', null, null, null, 'WALLET_BALANCE'));
        $this->assertSame('high', $c->classify('SOMETHING_NEW', null, null, null, 'LEDGER_INTEGRITY'));
    }
}
