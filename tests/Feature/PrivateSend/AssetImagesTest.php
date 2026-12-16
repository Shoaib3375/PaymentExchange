<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Models\Currency;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class AssetImagesTest extends TestCase
{
    use EnablesPrivateSend;
    use PreventsRealHttp;

    private const CODES = ['BTC', 'ETH', 'ETH-ERC20', 'USDT', 'USDT-ERC20', 'USDT-TRC20', 'USDC', 'USDC-SOL', 'SOL', 'TON', 'XLM', 'XRP'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        Cache::flush();
        // Start from a known state inside the test transaction: every code the catalog can look up is disabled.
        Currency::query()->whereIn('code', self::CODES)->update(['status' => 'disabled']);
        $this->enablePrivateSend();
    }

    private function currency(string $code, ?string $image, string $status = 'active'): void
    {
        $row = Currency::query()->where('code', $code)->first();
        if ($row) {
            $row->update(['image_path' => $image, 'status' => $status]);

            return;
        }
        Currency::factory()->create(['code' => $code, 'image_path' => $image, 'status' => $status]);
    }

    /** @return array<string, mixed> */
    private function item(string $asset, string $network): array
    {
        $rows = $this->getJson('/api/v1/private-send/assets')->assertOk()->json('data');
        foreach ($rows as $r) {
            if ($r['asset'] === $asset && $r['network'] === $network) {
                return $r;
            }
        }
        $this->fail("$asset/$network not listed");
    }

    public function test_network_specific_currency_image_is_resolved(): void
    {
        $this->currency('USDT-TRC20', 'currencies/cn_usdt_trc20.svg');
        $this->currency('USDT', 'currencies/base_usdt.svg');

        $this->assertSame('/storage/currencies/cn_usdt_trc20.svg', $this->item('USDT', 'TRX')['image_url']);
    }

    public function test_falls_back_to_the_base_asset_image(): void
    {
        $this->currency('USDT', 'currencies/base_usdt.svg');

        $this->assertSame('/storage/currencies/base_usdt.svg', $this->item('USDT', 'TRX')['image_url']);
        $this->assertSame('/storage/currencies/base_usdt.svg', $this->item('USDT', 'ETH')['image_url']);
    }

    public function test_native_eth_prefers_the_erc20_row(): void
    {
        $this->currency('ETH-ERC20', 'currencies/cn_eth_erc20.svg');
        $this->currency('ETH', 'currencies/ss_eth_eth.svg');

        $this->assertSame('/storage/currencies/cn_eth_erc20.svg', $this->item('ETH', 'ETH')['image_url']);
    }

    public function test_plain_ticker_assets_use_the_plain_code_and_full_urls_pass_through(): void
    {
        $this->currency('BTC', 'https://cdn.example.test/btc.svg');

        $this->assertSame('https://cdn.example.test/btc.svg', $this->item('BTC', 'BTC')['image_url']);
    }

    public function test_image_url_is_null_when_nothing_has_an_image(): void
    {
        $this->currency('XRP', null);
        $this->currency('XLM', '');

        $this->assertNull($this->item('XRP', 'XRP')['image_url']);
        $this->assertNull($this->item('XLM', 'XLM')['image_url']);
        $this->assertNull($this->item('TON', 'TON')['image_url']);
    }

    public function test_disabled_currencies_are_ignored(): void
    {
        $this->currency('SOL', 'currencies/cn_sol.svg', 'disabled');

        $this->assertNull($this->item('SOL', 'SOL')['image_url']);
    }

    public function test_item_keys_are_whitelisted(): void
    {
        $item = $this->item('BTC', 'BTC');

        $this->assertSame(['asset', 'network', 'display_name', 'min_receive', 'max_receive', 'memo', 'image_url'], array_keys($item));
    }

    public function test_one_currencies_query_then_served_from_cache(): void
    {
        $this->currency('BTC', 'currencies/cn_btc.svg');
        Cache::flush();

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/private-send/assets')->assertOk();
            $n = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], '"currencies"')));
            DB::disableQueryLog();

            return $n;
        };

        $this->assertSame(1, $count());
        $this->assertSame(0, $count());
    }
}
