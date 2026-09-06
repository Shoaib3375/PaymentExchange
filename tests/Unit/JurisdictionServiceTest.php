<?php

namespace Tests\Unit;

use App\Models\JurisdictionRule;
use App\Services\JurisdictionService;
use InvalidArgumentException;
use Tests\TestCase;

class JurisdictionServiceTest extends TestCase
{
    private JurisdictionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(JurisdictionService::class);
    }

    // ── Allow / block ─────────────────────────────────────────────────────────

    public function test_allows_country_with_matching_rule(): void
    {
        JurisdictionRule::create([
            'country_code'       => 'US',
            'customer_type'      => '*',
            'product'            => '*',
            'asset_code'         => '*',
            'allowed'            => true,
            'kyc_level_required' => 1,
            'active'             => true,
        ]);

        $user = $this->makeUser(['country' => 'US']);
        $result = $this->service->check($user);

        $this->assertTrue($result['allowed']);
    }

    public function test_blocks_restricted_country(): void
    {
        JurisdictionRule::create([
            'country_code'  => 'KP',
            'customer_type' => '*',
            'product'       => '*',
            'asset_code'    => '*',
            'allowed'       => false,
            'kyc_level_required' => 0,
            'active'        => true,
        ]);

        $user = $this->makeUser(['country' => 'KP']);
        $result = $this->service->check($user);

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('KP', $result['reason']);
    }

    public function test_default_deny_when_no_rule(): void
    {
        // No rules seeded
        $user = $this->makeUser(['country' => 'DE']);
        $result = $this->service->check($user);

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('No jurisdiction rule', $result['reason']);
    }

    public function test_wildcard_rule_matches_any_country(): void
    {
        $this->allowAllJurisdictions();

        $user = $this->makeUser(['country' => 'JP']);
        $result = $this->service->check($user);

        $this->assertTrue($result['allowed']);
    }

    public function test_specific_rule_wins_over_wildcard(): void
    {
        // Global allow
        $this->allowAllJurisdictions();

        // Specific block for IR
        JurisdictionRule::create([
            'country_code'       => 'IR',
            'customer_type'      => '*',
            'product'            => '*',
            'asset_code'         => '*',
            'allowed'            => false,
            'kyc_level_required' => 0,
            'active'             => true,
        ]);

        $this->service->flushCache();

        $user = $this->makeUser(['country' => 'IR']);
        $result = $this->service->check($user);

        $this->assertFalse($result['allowed']);
    }

    public function test_returns_limits_from_rule(): void
    {
        JurisdictionRule::create([
            'country_code'          => 'GB',
            'customer_type'         => '*',
            'product'               => '*',
            'asset_code'            => '*',
            'allowed'               => true,
            'kyc_level_required'    => 1,
            'daily_limit'           => '1000.00',
            'monthly_limit'         => '10000.00',
            'per_transaction_limit' => '500.00',
            'manual_review_required'=> false,
            'active'                => true,
        ]);

        $user = $this->makeUser(['country' => 'GB']);
        $result = $this->service->check($user);

        $this->assertSame('1000.00', $result['daily_limit']);
        $this->assertSame('10000.00', $result['monthly_limit']);
        $this->assertSame('500.00', $result['per_transaction_limit']);
    }

    // ── KYC level ─────────────────────────────────────────────────────────────

    public function test_assert_kyc_level_passes_when_approved(): void
    {
        $user = $this->makeUser(['kyc_status' => 'approved']);

        // Level 1 required, user has kyc approved = level 1
        $this->service->assertKycLevel($user, 1);

        $this->assertTrue(true); // No exception = pass
    }

    public function test_assert_kyc_level_throws_when_insufficient(): void
    {
        $user = $this->makeUser(['kyc_status' => 'pending']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('KYC level');

        $this->service->assertKycLevel($user, 1);
    }

    // ── Transaction limit ─────────────────────────────────────────────────────

    public function test_assert_transaction_limit_passes_within_limit(): void
    {
        JurisdictionRule::create([
            'country_code'          => 'AU',
            'customer_type'         => '*',
            'product'               => '*',
            'asset_code'            => '*',
            'allowed'               => true,
            'kyc_level_required'    => 1,
            'per_transaction_limit' => '500.00',
            'active'                => true,
        ]);

        $user = $this->makeUser(['country' => 'AU']);
        $this->service->assertTransactionLimit($user, '499.00');

        $this->assertTrue(true); // No exception
    }

    public function test_assert_transaction_limit_throws_when_exceeded(): void
    {
        JurisdictionRule::create([
            'country_code'          => 'AU',
            'customer_type'         => '*',
            'product'               => '*',
            'asset_code'            => '*',
            'allowed'               => true,
            'kyc_level_required'    => 1,
            'per_transaction_limit' => '500.00',
            'active'                => true,
        ]);

        $user = $this->makeUser(['country' => 'AU']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('per-transaction limit');

        $this->service->assertTransactionLimit($user, '501.00');
    }

    // ── Cache ─────────────────────────────────────────────────────────────────

    public function test_upsert_rule_flushes_cache(): void
    {
        // First check (no rule) — denied
        $user = $this->makeUser(['country' => 'NZ']);
        $this->assertFalse($this->service->check($user)['allowed']);

        // Upsert an allow rule
        $this->service->upsertRule([
            'country_code'       => 'NZ',
            'customer_type'      => '*',
            'product'            => '*',
            'asset_code'         => '*',
            'allowed'            => true,
            'kyc_level_required' => 1,
        ]);

        // Now should be allowed
        $this->assertTrue($this->service->check($user)['allowed']);
    }
}
