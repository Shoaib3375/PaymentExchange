<?php

namespace Tests\Feature\Hotfix;

use App\Http\Controllers\Api\Admin\CurrencyController;
use App\Models\Currency;
use App\Models\Wallet;
use App\Services\ExchangeRateService;
use App\Services\ExchangeService;
use App\Services\WalletLedgerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FE-M00.1 group A: H1 (normalize), H2 (rate drift), H4 (currency delete guard).
 */
class HotfixGroupATest extends TestCase
{
    // ── H1 ────────────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('amounts')]
    public function test_h1_debit_removes_exact_amount(string $amount, string $expectedBalance): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $svc = app(WalletLedgerService::class);
        $wallet = $svc->getOrCreateWallet($user, $usdt);
        $wallet->update(['balance' => '5000.00000000']);

        $tx = $svc->debit($wallet, $amount, 'exchange_debit');

        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, $expectedBalance, 8));
        $this->assertSame(0, bccomp(ltrim((string) $tx->amount, '-'), $amount, 8));
    }

    public static function amounts(): array
    {
        return [
            'integer 100'      => ['100', '4900'],
            'integer 1000'     => ['1000', '4000'],
            'integer 10'       => ['10', '4990'],
            'integer 250'      => ['250', '4750'],
            'zero'             => ['0', '5000'],
            'fraction 100.50'  => ['100.50', '4899.5'],
            'padded 100.0..0'  => ['100.00000000', '4900'],
            'fraction 250.50'  => ['250.50', '4749.5'],
        ];
    }

    public function test_h1_sell_exchange_debits_full_amount_and_reject_refunds_exactly(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user = $this->makeUser();
        $admin = $this->makeAdmin();
        $ledger = app(WalletLedgerService::class);
        $wallet = $ledger->getOrCreateWallet($user, $usdt);
        $wallet->update(['balance' => '1000.00000000']);

        $svc = app(ExchangeService::class);
        $req = $svc->createForUser($user, [
            'from_currency_id' => $usdt->id,
            'to_currency_id'   => $usdc->id,
            'amount'           => '100',
            'type'             => 'sell',
        ]);

        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '900', 8));

        $svc->reject($req, $admin, 'test');

        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));
    }

    // ── H2 ────────────────────────────────────────────────────────────────────

    public function test_h2_currency_without_source_rate_keeps_previous_rate(): void
    {
        Cache::flush();
        Http::fake(['*' => Http::response([], 500)]);

        $currency = Currency::factory()->create([
            'code'            => 'ZZQ',
            'type'            => 'fiat',
            'source'          => 'classic',
            'status'          => 'active',
            'rate_to_base'    => '0.12345678',
            'conversion_rate' => '0.12345678',
        ]);

        for ($i = 0; $i < 5; $i++) {
            app(ExchangeRateService::class)->syncRates();
        }

        $fresh = $currency->fresh();
        $this->assertSame('0.12345678', number_format((float) $fresh->rate_to_base, 8, '.', ''));
        $this->assertSame('0.12345678', number_format((float) $fresh->conversion_rate, 8, '.', ''));
        $this->assertSame(0, \App\Models\ExchangeRateHistory::where('currency_id', $currency->id)->count());
    }

    // ── H4 ────────────────────────────────────────────────────────────────────

    public function test_h4_referenced_currency_is_not_deleted(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $wallet = app(WalletLedgerService::class)->getOrCreateWallet($user, $usdt);
        $wallet->update(['balance' => '500.00000000']);

        $response = app(CurrencyController::class)->destroy($usdt);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertNotNull(Currency::find($usdt->id));
        $this->assertSame(0, bccomp((string) Wallet::find($wallet->id)->balance, '500', 8));
    }

    public function test_h4_unreferenced_currency_is_deleted(): void
    {
        $currency = Currency::factory()->create(['code' => 'ZZD', 'status' => 'active']);

        $response = app(CurrencyController::class)->destroy($currency);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull(Currency::find($currency->id));
    }
}
