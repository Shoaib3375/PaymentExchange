<?php

declare(strict_types=1);

namespace Tests\Unit\Reconciliation;

use App\Services\Reconciliation\SeverityClassifier;
use Tests\TestCase;

/**
 * CHARACTERIZATION test. Pins the six explicitly-medium case types in the real
 * config('fintech.reconciliation.severity') at 'medium' for amounts below the USD thresholds.
 *
 * Each type is pending individual owner review (see
 * .agents/tasks/fintech-m00/severity-medium-review-checklist.md). If this test fails, a config
 * value was changed without that review. Do not "fix" the test; take the change to the owner.
 */
class SeverityMediumCaseTypesCharacterizationTest extends TestCase
{
    /** Pending individual owner review: every entry below. */
    private const MEDIUM_PENDING_REVIEW = [
        'MISSING_INTERNAL',
        'MISSING_EXTERNAL',
        'AMOUNT_MISMATCH',
        'STATUS_MISMATCH',
        'UNMATCHED_DEPOSIT',
        'FEE_DISCREPANCY',
    ];

    private function usd(): \Closure
    {
        return fn (string $a): array => $a === 'USD'
            ? ['ok' => true, 'rate' => '1', 'source' => 'identity', 'timestamp' => null, 'reason' => null]
            : ['ok' => false, 'rate' => null, 'source' => null, 'timestamp' => null, 'reason' => 'not_usd_pegged'];
    }

    public function test_config_lists_exactly_these_six_as_medium(): void
    {
        $rules = config('fintech.reconciliation.severity.by_case_type');
        $medium = array_keys(array_filter($rules, fn ($v) => $v === 'medium'));

        sort($medium);
        $expected = self::MEDIUM_PENDING_REVIEW;
        sort($expected);

        $this->assertSame($expected, $medium);
    }

    public function test_each_pending_type_classifies_medium_through_the_real_classifier(): void
    {
        $c = new SeverityClassifier(config('fintech.reconciliation.severity'), $this->usd());

        foreach (self::MEDIUM_PENDING_REVIEW as $type) {
            $this->assertSame('medium', $c->classify($type), "{$type} without amount");
            $this->assertSame('medium', $c->classify($type, '999.99', 'USD'), "{$type} just under high threshold");
            $this->assertSame('high', $c->classify($type, '1000', 'USD'), "{$type} at high threshold");
            $this->assertSame('critical', $c->classify($type, '10000', 'USD'), "{$type} at critical threshold");
        }
    }

    public function test_unnormalizable_amount_bumps_medium_to_high_but_not_critical(): void
    {
        $c = new SeverityClassifier(config('fintech.reconciliation.severity'), $this->usd());

        foreach (self::MEDIUM_PENDING_REVIEW as $type) {
            $this->assertSame('high', $c->classify($type, '5000', 'XYZ'), $type);
        }
    }
}
