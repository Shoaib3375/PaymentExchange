<?php

namespace Tests\Unit;

use App\Models\Network;
use App\Services\FeeCalculator;
use App\Services\QuoteService;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Tests\TestCase;

class QuoteServiceTest extends TestCase
{
    private QuoteService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new QuoteService(new FeeCalculator());
        Config::set('exchange.quote_ttl_seconds', 30);
    }

    // ── requestQuote ──────────────────────────────────────────────────────────

    public function test_request_quote_creates_pending_quote(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        $this->assertSame('pending', $quote->status);
        $this->assertSame($usdt->id, $quote->sell_currency_id);
        $this->assertSame($usdc->id, $quote->buy_currency_id);
        $this->assertSame($user->id, $quote->user_id);
        $this->assertTrue($quote->expires_at->isAfter(now()));
        $this->assertNotEmpty($quote->uuid);
    }

    public function test_quote_has_correct_ttl(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        // expires_at should be ~30 seconds from now
        $this->assertEqualsWithDelta(30, $quote->secondsUntilExpiry(), 2);
    }

    public function test_request_quote_validates_sell_network(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Network 'INVALID' is not supported");

        $this->service->requestQuote($user, [
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'INVALID',
        ]);
    }

    public function test_request_quote_validates_network_deposit_enabled(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        // Link with deposit disabled
        $this->linkAssetNetwork($usdt, $network, ['deposit_enabled' => false]);
        $user = $this->makeUser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not supported');

        $this->service->requestQuote($user, [
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'TRC20',
        ]);
    }

    public function test_request_quote_rejects_same_asset_pair(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('different');

        $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDT',
            'sell_amount' => '100',
        ]);
    }

    public function test_request_quote_rejects_unsupported_asset(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Asset 'XYZ' is not supported");

        $this->service->requestQuote($user, [
            'sell_asset'  => 'XYZ',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── Native coin alias (ETH → ETH-ERC20) ──────────────────────────────────

    private function makeCurrencyLike(string $code, string $source): \App\Models\Currency
    {
        return \App\Models\Currency::factory()->create([
            'code'            => $code,
            'name'            => $code,
            'type'            => 'crypto',
            'source'          => $source,
            'status'          => 'active',
            'conversion_rate' => '1.00000000',
            'rate_to_base'    => '1.00000000',
            'min_sell'        => '10.00000000',
            'max_sell'        => '5000.00000000',
            'min_buy'         => '10.00000000',
            'max_buy'         => '5000.00000000',
            'buy_fixed_charge'    => '0.00000000',
            'buy_percent_charge'  => 0.0,
            'sell_fixed_charge'   => '0.00000000',
            'sell_percent_charge' => 0.0,
            'percent_decrease_for_buy'  => 0.0,
            'percent_increase_for_sell' => 0.0,
            'available_for_buy'  => true,
            'available_for_sell' => true,
            'decimal_places'     => 8,
        ]);
    }

    public function test_bare_native_ticker_resolves_to_suffixed_code(): void
    {
        $this->makeStablecoins();
        $ethErc20 = $this->makeCurrencyLike('ETH-ERC20', 'live');

        $quote = $this->service->requestQuote($this->makeUser(), [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'eth',
            'sell_amount' => '100',
        ]);

        $this->assertSame($ethErc20->id, $quote->buy_currency_id);
    }

    public function test_exact_code_wins_over_native_alias(): void
    {
        $this->makeStablecoins();
        $this->makeCurrencyLike('ETH-ERC20', 'live');
        $bare = $this->makeCurrencyLike('ETH', 'classic');

        $quote = $this->service->requestQuote($this->makeUser(), [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'ETH',
            'sell_amount' => '100',
        ]);

        $this->assertSame($bare->id, $quote->buy_currency_id);
    }

    public function test_unknown_asset_without_alias_still_rejected(): void
    {
        $this->makeStablecoins();
        $this->makeCurrencyLike('ETH-ERC20', 'live');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Asset 'NOPE' is not supported");

        $this->service->requestQuote($this->makeUser(), [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'NOPE',
            'sell_amount' => '100',
        ]);
    }

    public function test_request_quote_enforces_min_amount(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum');

        $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '1',  // below 10
        ]);
    }

    public function test_request_quote_enforces_max_amount(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum');

        $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '999999',
        ]);
    }

    // ── acceptQuote ───────────────────────────────────────────────────────────

    public function test_accept_quote_transitions_to_accepted(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        $accepted = $this->service->acceptQuote($user, $quote);

        $this->assertSame('accepted', $accepted->status);
        $this->assertNotNull($accepted->accepted_at);
    }

    public function test_accept_quote_rejects_expired_quote(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        // Force expire
        $quote->update(['expires_at' => now()->subMinute()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('expired');

        $this->service->acceptQuote($user, $quote);
    }

    public function test_accept_quote_rejects_wrong_user(): void
    {
        $this->makeStablecoins();
        $owner = $this->makeUser();
        $other = $this->makeUser(['email' => 'other@example.com']);

        $quote = $this->service->requestQuote($owner, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not belong');

        $this->service->acceptQuote($other, $quote);
    }

    public function test_accept_quote_is_idempotent_via_row_lock(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        $this->service->acceptQuote($user, $quote);

        // Second accept should fail gracefully
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already been accepted');

        $this->service->acceptQuote($user, $quote->fresh());
    }

    // ── expiry ────────────────────────────────────────────────────────────────

    public function test_expire_stale_quotes_bulk_marks_expired(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        // Create 3 quotes then force expire
        for ($i = 0; $i < 3; $i++) {
            $q = $this->service->requestQuote($user, [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ]);
            $q->update(['expires_at' => now()->subMinute()]);
        }

        $count = $this->service->expireStaleQuotes();

        $this->assertSame(3, $count);
    }

    public function test_is_valid_returns_false_after_expiry(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = $this->service->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        $this->assertTrue($quote->isValid());

        $quote->update(['expires_at' => now()->subSecond()]);

        $this->assertFalse($quote->fresh()->isValid());
    }
}
