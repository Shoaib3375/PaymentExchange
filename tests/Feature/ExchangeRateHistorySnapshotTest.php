<?php
namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use App\Services\ExchangeRateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateHistorySnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function fakeEurPerUsd(string $eurPerUsd): void
    {
        Cache::flush();
        // Http::fake() stubs accumulate (first match wins), so reset the factory each time.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'open.er-api.com/*'       => Http::response(['rates' => ['EUR' => (float) $eurPerUsd]], 200),
            'api.coingecko.com/*'     => Http::response([], 200),
            'api.changenow.io/*'      => Http::response([], 200),
        ]);
    }

    private function makeEur(): Currency
    {
        return Currency::factory()->create([
            'code'            => 'EUR',
            'type'            => 'fiat',
            'source'          => 'classic',
            'status'          => 'active',
            'rate_to_base'    => '1.10000000',
            'conversion_rate' => '1.10000000',
        ]);
    }

    public function test_first_sync_writes_a_history_row_and_unchanged_rate_does_not_add_another(): void
    {
        $eur = $this->makeEur();

        $this->fakeEurPerUsd('0.8');   // 1 EUR = 1.25 USD
        app(ExchangeRateService::class)->syncRates();
        $this->assertSame(1, ExchangeRateHistory::where('currency_id', $eur->id)->count());
        $this->assertSame('1.25000000', (string) $eur->fresh()->rate_to_base);

        $this->fakeEurPerUsd('0.8');   // unchanged
        app(ExchangeRateService::class)->syncRates();
        $this->assertSame(1, ExchangeRateHistory::where('currency_id', $eur->id)->count());
    }

    public function test_changed_rate_adds_a_history_row(): void
    {
        $eur = $this->makeEur();

        $this->fakeEurPerUsd('0.8');
        app(ExchangeRateService::class)->syncRates();

        $this->fakeEurPerUsd('0.5');   // 1 EUR = 2 USD
        app(ExchangeRateService::class)->syncRates();

        $this->assertSame(2, ExchangeRateHistory::where('currency_id', $eur->id)->count());
        $this->assertSame('2.00000000', (string) ExchangeRateHistory::where('currency_id', $eur->id)->orderByDesc('id')->value('rate'));
    }
}
