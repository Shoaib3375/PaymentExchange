<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\PrivateSendJurisdictionPolicy;
use App\Models\JurisdictionRule;
use App\Models\User;
use App\Services\JurisdictionService;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class JurisdictionPolicyTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private function rule(array $o = []): JurisdictionRule
    {
        return JurisdictionRule::create(array_merge([
            'country_code' => 'US', 'customer_type' => '*', 'product' => 'private_send', 'asset_code' => '*',
            'allowed' => true, 'kyc_level_required' => 0, 'manual_review_required' => false, 'active' => true,
        ], $o));
    }

    private function policy(): PrivateSendJurisdictionPolicy
    {
        return new PrivateSendJurisdictionPolicy;
    }

    private function guestRequest(?string $country): Request
    {
        return Request::create('/x', 'POST', [], [], [], $country === null ? [] : ['HTTP_CF_IPCOUNTRY' => $country]);
    }

    public function test_no_row_denies(): void
    {
        $d = $this->policy()->forUser($this->makeUser(['country' => 'US']), 'USDT');

        $this->assertFalse($d->allowed);
        $this->assertSame('no_rule', $d->reason);
    }

    public function test_wildcard_allow_rows_do_not_allow_private_send(): void
    {
        $this->allowAllJurisdictions();
        $this->rule(['country_code' => '*', 'product' => 'private_send']);
        $this->rule(['country_code' => 'US', 'product' => '*']);
        $this->rule(['country_code' => 'US', 'product' => 'exchange']);

        $this->assertFalse($this->policy()->forUser($this->makeUser(['country' => 'US']), 'USDT')->allowed);
    }

    public function test_explicit_allow_row_allows_and_returns_a_rule_reference(): void
    {
        $rule = $this->rule();

        $d = $this->policy()->forUser($this->makeUser(['country' => 'us']), 'USDT');

        $this->assertTrue($d->allowed);
        $this->assertSame('US', $d->country);
        $this->assertSame('jurisdiction_rules:'.$rule->id, $d->ruleRef);
    }

    public function test_other_countries_stay_denied(): void
    {
        $this->rule(['country_code' => 'US']);

        $this->assertFalse($this->policy()->forUser($this->makeUser(['country' => 'DE']), 'USDT')->allowed);
    }

    public function test_asset_specific_row_beats_the_wildcard_asset_row(): void
    {
        $this->rule(['asset_code' => '*', 'allowed' => true]);
        $this->rule(['asset_code' => 'USDT', 'allowed' => false]);

        $this->assertFalse($this->policy()->forUser($this->makeUser(['country' => 'US']), 'USDT')->allowed);
        $this->assertTrue($this->policy()->forUser($this->makeUser(['country' => 'US']), 'BTC')->allowed);
    }

    public function test_inactive_denied_and_manual_review_rows_do_not_allow(): void
    {
        $this->rule(['active' => false]);
        $this->assertSame('no_rule', $this->policy()->forUser($this->makeUser(['country' => 'US']), 'USDT')->reason);

        JurisdictionRule::query()->delete();
        $this->rule(['allowed' => false]);
        $this->assertSame('rule_denies', $this->policy()->forUser($this->makeUser(['country' => 'US']), 'USDT')->reason);

        JurisdictionRule::query()->delete();
        $this->rule(['manual_review_required' => true]);
        $this->assertSame('manual_review_required', $this->policy()->forUser($this->makeUser(['country' => 'US']), 'USDT')->reason);
    }

    public function test_kyc_level_requires_an_approved_user_and_always_denies_guests(): void
    {
        config(['exchange.trust_country_header' => true]);
        $this->rule(['kyc_level_required' => 1]);

        $this->assertTrue($this->policy()->forUser($this->makeUser(['country' => 'US', 'kyc_status' => 'approved']), 'USDT')->allowed);
        $this->assertSame('kyc_required', $this->policy()->forUser($this->makeUser(['country' => 'US', 'kyc_status' => 'pending']), 'USDT')->reason);
        $this->assertSame('kyc_required', $this->policy()->forGuest($this->guestRequest('US'), 'USDT')->reason);
    }

    public function test_user_without_a_usable_country_is_denied(): void
    {
        $this->rule();

        foreach ([null, '', '1', 'XX', 'Atlantis'] as $country) {
            $d = $this->policy()->forUser(new User(['country' => $country]), 'USDT');
            $this->assertFalse($d->allowed, (string) $country);
        }
    }

    public function test_user_country_given_as_name_or_alpha3_is_judged_by_the_matching_rule(): void
    {
        $this->rule();
        foreach (['United States', 'USA', ' united states of america '] as $country) {
            $d = $this->policy()->forUser(new User(['country' => $country]), 'USDT');
            $this->assertTrue($d->allowed, $country);
            $this->assertSame('US', $d->country);
        }
        $this->assertSame('no_rule', $this->policy()->forUser(new User(['country' => 'Germany']), 'USDT')->reason);
        $this->assertSame('country_unknown', $this->policy()->forUser(new User(['country' => 'Atlantis']), 'USDT')->reason);
    }

    public function test_guest_without_a_trusted_country_is_denied_even_if_the_guest_policy_allows_unknown(): void
    {
        $this->rule();
        config(['exchange.trust_country_header' => false, 'exchange.guest_unknown_country_policy' => 'allow']);

        $d = $this->policy()->forGuest($this->guestRequest('US'), 'USDT');

        $this->assertFalse($d->allowed);
        $this->assertSame('country_unknown', $d->reason);
    }

    public function test_guest_with_a_trusted_country_header_is_judged_by_the_private_send_rows(): void
    {
        config(['exchange.trust_country_header' => true]);

        $this->assertFalse($this->policy()->forGuest($this->guestRequest('US'), 'USDT')->allowed);

        $this->rule();
        $this->assertTrue($this->policy()->forGuest($this->guestRequest('US'), 'USDT')->allowed);
        $this->assertFalse($this->policy()->forGuest($this->guestRequest('DE'), 'USDT')->allowed);
        $this->assertFalse($this->policy()->forGuest($this->guestRequest(null), 'USDT')->allowed);
        $this->assertFalse($this->policy()->forGuest($this->guestRequest('XX'), 'USDT')->allowed);
        $this->assertFalse($this->policy()->forGuest($this->guestRequest('T1'), 'USDT')->allowed);
        $this->assertFalse($this->policy()->forGuest($this->guestRequest('USA'), 'USDT')->allowed);
    }

    public function test_adding_private_send_rows_does_not_change_the_shared_service_for_other_products(): void
    {
        $service = app(JurisdictionService::class);
        $service->flushCache();
        $before = $service->checkCountry('US', 'exchange');

        $this->rule();
        $service->flushCache();

        $this->assertSame($before, $service->checkCountry('US', 'exchange'));
    }
}
