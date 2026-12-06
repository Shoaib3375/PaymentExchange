<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\Currency;
use App\Models\Network;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirement 3: supported stablecoin and cryptocurrency pairs are preserved. A representative set
 * (USDT on several networks, USDC, BTC, ETH) must stay listed and quotable by an unauthenticated
 * guest, with every fintech governance/wallet/ledger flag off and on.
 */
#[Group('guest-exchange-regression')]
class GuestSupportedPairsPreservedTest extends TestCase
{
    use GuestFlowHelpers;

    /** @var array<string, Currency> */
    private array $assets = [];

    /** @var array<string, Network> */
    private array $networks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
        $this->liveProviders(['changenow' => '98.00', 'simpleswap' => '99.50']);

        $usdt = Currency::where('code', 'USDT')->firstOrFail();
        $usdc = Currency::where('code', 'USDC')->firstOrFail();
        $btc  = $this->liveAsset('BTC', 'crypto', '60000.00000000');
        $eth  = $this->liveAsset('ETH', 'crypto', '3000.00000000');
        $this->assets = ['USDT' => $usdt, 'USDC' => $usdc, 'BTC' => $btc, 'ETH' => $eth];

        foreach (['TRC20', 'ERC20', 'BEP20', 'BTC', 'ETH'] as $id) {
            $this->networks[$id] = Network::factory()->create(['identifier' => 'R' . $id, 'name' => "Regression {$id}"]);
        }
        foreach (['TRC20', 'ERC20', 'BEP20'] as $id) {
            $this->linkAssetNetwork($usdt, $this->networks[$id]);
        }
        $this->linkAssetNetwork($usdc, $this->networks['ERC20']);
        $this->linkAssetNetwork($btc, $this->networks['BTC']);
        $this->linkAssetNetwork($eth, $this->networks['ETH']);
    }

    private function liveAsset(string $code, string $type, string $rate): Currency
    {
        return Currency::factory()->create([
            'code' => $code, 'type' => $type, 'source' => 'live', 'rate_to_base' => $rate, 'conversion_rate' => $rate,
        ]);
    }

    /** @return array<string, array{0: bool}> */
    public static function flagStates(): array
    {
        return ['fintech flags off (default)' => [false], 'fintech flags on' => [true]];
    }

    #[DataProvider('flagStates')]
    public function test_representative_stablecoins_and_cryptocurrencies_are_still_listed(bool $flagsOn): void
    {
        $flagsOn && $this->enableAllFintechFlags();

        $codes = collect($this->getJson('/api/v1/currencies')->assertOk()->json('data'))
            ->pluck('code')->all();
        foreach (['USDT', 'USDC', 'BTC', 'ETH'] as $code) {
            $this->assertContains($code, $codes, "{$code} must stay listed for guests.");
        }
    }

    #[DataProvider('flagStates')]
    public function test_usdt_networks_and_other_asset_networks_are_still_returned(bool $flagsOn): void
    {
        $flagsOn && $this->enableAllFintechFlags();

        $expected = ['USDT' => ['RTRC20', 'RERC20', 'RBEP20'], 'USDC' => ['RERC20'], 'BTC' => ['RBTC'], 'ETH' => ['RETH']];
        foreach ($expected as $code => $identifiers) {
            $res = $this->getJson("/api/v1/currencies/{$this->assets[$code]->id}/networks")->assertOk();
            $got = collect($res->json('data'))->pluck('network.identifier')->sort()->values()->all();
            sort($identifiers);
            $this->assertSame($identifiers, $got, "{$code} networks changed.");
        }

        $all = collect($this->getJson('/api/v1/networks')->assertOk()->json('data'))->pluck('identifier')->all();
        foreach (['RTRC20', 'RERC20', 'RBEP20', 'RBTC', 'RETH'] as $id) {
            $this->assertContains($id, $all);
        }
    }

    #[DataProvider('flagStates')]
    public function test_pair_network_endpoint_still_answers_for_representative_pairs(bool $flagsOn): void
    {
        $flagsOn && $this->enableAllFintechFlags();

        foreach ([['USDT', 'USDC'], ['USDT', 'BTC'], ['BTC', 'ETH'], ['ETH', 'USDT'], ['USDC', 'BTC']] as [$sell, $buy]) {
            $this->getJson("/api/v1/pairs/{$sell}/{$buy}/networks")->assertOk()
                ->assertJsonPath('sell_asset', $sell)->assertJsonPath('buy_asset', $buy);
        }
    }

    #[DataProvider('flagStates')]
    public function test_representative_pairs_are_still_quotable_by_an_unauthenticated_guest(bool $flagsOn): void
    {
        $flagsOn && $this->enableAllFintechFlags();

        foreach ([['USDT', 'USDC', '100'], ['USDC', 'USDT', '100'], ['USDT', 'BTC', '100'], ['USDT', 'ETH', '100'], ['BTC', 'ETH', '100'], ['ETH', 'USDC', '100']] as [$sell, $buy, $amount]) {
            $this->flushHeaders();
            $this->postJson('/api/v1/quotes', [
                'sell_asset' => $sell, 'buy_asset' => $buy, 'sell_amount' => $amount, 'provider' => 'changenow',
            ])->assertStatus(201);
        }
    }

    public function test_guest_order_for_a_crypto_pair_is_still_created_with_flags_on(): void
    {
        $this->enableAllFintechFlags();

        $this->flushHeaders();
        $q = $this->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'BTC', 'sell_amount' => '100', 'provider' => 'simpleswap',
        ])->assertStatus(201)->json();

        $this->guestCreate($q['quote_id'])->assertStatus(201)->assertJsonPath('is_guest', true);
    }
}
