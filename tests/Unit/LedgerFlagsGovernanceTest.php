<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Ledger\LedgerFlags;
use Illuminate\Foundation\Testing\WithFaker;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for LedgerFlags::assertAuthoritativeAllowed().
 *
 * Verifies that the guard reads from config('fintech.governance.enforce') and
 * config('fintech.governance.signed_off') and throws when either is false.
 *
 * FE-M09a requirement: LedgerFlags must correctly read governance flags.
 */
class LedgerFlagsGovernanceTest extends TestCase
{
    public function test_asserts_authoritative_allowed_throws_when_both_flags_are_false(): void
    {
        config([
            'fintech.governance.enforce'    => false,
            'fintech.governance.signed_off' => false,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/INV-GATE-1/');

        LedgerFlags::assertAuthoritativeAllowed();
    }

    public function test_asserts_authoritative_allowed_throws_when_only_enforce_is_false(): void
    {
        config([
            'fintech.governance.enforce'    => false,
            'fintech.governance.signed_off' => true,
        ]);

        $this->expectException(RuntimeException::class);

        LedgerFlags::assertAuthoritativeAllowed();
    }

    public function test_asserts_authoritative_allowed_throws_when_only_signed_off_is_false(): void
    {
        config([
            'fintech.governance.enforce'    => true,
            'fintech.governance.signed_off' => false,
        ]);

        $this->expectException(RuntimeException::class);

        LedgerFlags::assertAuthoritativeAllowed();
    }

    public function test_asserts_authoritative_allowed_passes_when_both_flags_are_true(): void
    {
        config([
            'fintech.governance.enforce'    => true,
            'fintech.governance.signed_off' => true,
        ]);

        // Should not throw.
        LedgerFlags::assertAuthoritativeAllowed();

        // Reset to safe defaults for other tests.
        config([
            'fintech.governance.enforce'    => false,
            'fintech.governance.signed_off' => false,
        ]);

        $this->assertTrue(true); // Test passed without exception.
    }

    public function test_governance_config_defaults_are_false(): void
    {
        // The raw config file must ship with false defaults (not relying on env vars).
        $defaults = (include config_path('fintech.php'))['governance'];

        $this->assertFalse($defaults['enforce'],    'governance.enforce must default to false');
        $this->assertFalse($defaults['signed_off'], 'governance.signed_off must default to false');
    }

    public function test_step_up_config_defaults_are_safe(): void
    {
        $stepUp = config('fintech.governance.step_up');

        $this->assertIsArray($stepUp);
        $this->assertFalse($stepUp['enabled'], 'step_up.enabled must default to false');
        $this->assertSame(900, $stepUp['window_seconds']);
        $this->assertContains('approve-withdrawal', $stepUp['required_actions']);
        $this->assertContains('adjust-wallet-balance', $stepUp['required_actions']);
        $this->assertContains('emergency-override', $stepUp['required_actions']);
    }

    public function test_maker_checker_config_defaults_exist(): void
    {
        $mc = config('fintech.governance.maker_checker');

        $this->assertIsArray($mc);
        $this->assertSame(10000, $mc['large_withdrawal_threshold']);
        $this->assertSame(1000, $mc['manual_adjustment_threshold']);
        $this->assertSame(500, $mc['ledger_correction_threshold']);
    }
}
