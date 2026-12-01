<?php

namespace Tests\Unit\Money;

use App\Domain\Money\AssetId;
use App\Domain\Money\Exceptions\AssetMismatchException;
use App\Domain\Money\Exceptions\MoneyException;
use App\Domain\Money\Fx\CustomerQuote;
use App\Domain\Money\Fx\Direction;
use App\Domain\Money\Fx\Rate;
use App\Domain\Money\Money;
use App\Domain\Money\RoundingMode;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * FE-M01 part A FX value objects. Traceability: AT-M01-01 (no float, mismatch),
 * AT-M01-02 (rounding recorded on quotes), AT-M01-04 (quote values fixed at quote time).
 */
class FxTest extends TestCase
{
    private AssetId $usdt;
    private AssetId $bdt;
    private DateTimeImmutable $t0;

    protected function setUp(): void
    {
        $this->usdt = AssetId::of('TRON:TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 6);
        $this->bdt = AssetId::of('fiat:BDT', 2);
        $this->t0 = new DateTimeImmutable('2026-11-21 10:00:00.250000', new DateTimeZone('UTC'));
    }

    private function rate(string $bid = '120.10', string $ask = '121.30'): Rate
    {
        return Rate::of($this->usdt, $this->bdt, $bid, $ask, 'test-source', $this->t0);
    }

    #[Group('AT-M01-04')]
    public function test_rate_derives_mid_and_spread(): void
    {
        $r = $this->rate();
        $this->assertSame('120.7', rtrim((string) $r->mid, '0'));
        $this->assertSame('1.20', $r->spread());
        $this->assertSame('99.42', substr($r->spreadBps(), 0, 5));
        $this->assertSame('121.30', (string) $r->rateFor(Direction::BUY));
        $this->assertSame('120.10', (string) $r->rateFor(Direction::SELL));
    }

    #[Group('AT-M01-04')]
    public function test_rate_validation(): void
    {
        $cases = [
            'bid above ask' => fn () => $this->rate('2', '1'),
            'zero bid' => fn () => $this->rate('0', '1'),
            'negative' => fn () => $this->rate('-1', '1'),
            'exponent' => fn () => $this->rate('1e2', '121'),
            'over precision' => fn () => $this->rate('1.0000000000000000001', '2'),
            'same asset' => fn () => Rate::of($this->bdt, $this->bdt, '1', '1', 's', $this->t0),
            'mid outside' => fn () => Rate::of($this->usdt, $this->bdt, '1', '2', 's', $this->t0, '3'),
            'empty source' => fn () => Rate::of($this->usdt, $this->bdt, '1', '2', '', $this->t0),
        ];
        foreach ($cases as $name => $fn) {
            try {
                $fn();
                $this->fail("accepted: {$name}");
            } catch (MoneyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Group('AT-M01-02')]
    #[Group('AT-M01-04')]
    public function test_customer_quote_golden_buy_and_sell(): void
    {
        $r = $this->rate();

        // SELL 10.123456 USDT at bid 120.10 = 1215.8270656 exactly, FLOOR to 2 places
        $sell = CustomerQuote::create($r, Direction::SELL, Money::of($this->usdt, '10.123456'), RoundingMode::FLOOR, $this->t0, 30);
        $this->assertSame('1215.82', $sell->quoteAmount->toString());
        $this->assertSame('1215.82706560', $sell->rounding->exact->toExactString());
        $this->assertSame('120.10', $sell->customerRate());

        // BUY same amount at ask 121.30 = 1227.9752128 exactly, CEILING
        $buy = CustomerQuote::create($r, Direction::BUY, Money::of($this->usdt, '10.123456'), RoundingMode::CEILING, $this->t0, 30);
        $this->assertSame('1227.98', $buy->quoteAmount->toString());
        $this->assertSame('121.30', $buy->customerRate());
        $this->assertTrue($buy->rounding->residual->isNegative(), 'CEILING rounds up, exact - rounded is negative');
        $this->assertTrue($buy->rounding->residual->add($buy->quoteAmount)->equals($buy->rounding->exact));
    }

    #[Group('AT-M01-04')]
    public function test_quote_expiry_and_timestamps(): void
    {
        $q = CustomerQuote::create($this->rate(), Direction::BUY, Money::of($this->usdt, '1'), RoundingMode::FLOOR, $this->t0, 30);
        $this->assertSame('2026-11-21 10:00:30.250000', $q->expiresAt->format('Y-m-d H:i:s.u'));
        $this->assertFalse($q->isExpiredAt($this->t0->modify('+29 seconds')));
        $this->assertTrue($q->isExpiredAt($this->t0->modify('+30 seconds')));
        $this->assertSame('v1', $q->pricingVersion);
    }

    #[Group('AT-M01-01')]
    #[Group('AT-M01-04')]
    public function test_quote_rejects_wrong_assets_and_bad_input(): void
    {
        $r = $this->rate();
        $other = AssetId::of('ETH:0xdac17f958d2ee523a2206206994597c13d831ec7', 6);

        $bad = [
            'wrong base asset' => [AssetMismatchException::class, fn () => CustomerQuote::create($r, Direction::BUY, Money::of($other, '1'), RoundingMode::FLOOR, $this->t0, 30)],
            'fee in base asset' => [AssetMismatchException::class, fn () => CustomerQuote::create($r, Direction::BUY, Money::of($this->usdt, '1'), RoundingMode::FLOOR, $this->t0, 30, 'v1', Money::of($this->usdt, '1'))],
            'zero amount' => [MoneyException::class, fn () => CustomerQuote::create($r, Direction::BUY, Money::zero($this->usdt), RoundingMode::FLOOR, $this->t0, 30)],
            'zero ttl' => [MoneyException::class, fn () => CustomerQuote::create($r, Direction::BUY, Money::of($this->usdt, '1'), RoundingMode::FLOOR, $this->t0, 0)],
        ];
        foreach ($bad as $name => [$class, $fn]) {
            try {
                $fn();
                $this->fail("accepted: {$name}");
            } catch (MoneyException $e) {
                $this->assertInstanceOf($class, $e, $name);
            }
        }
    }

    #[Group('AT-M01-01')]
    public function test_convert_to_rejects_same_asset_and_bad_rate(): void
    {
        $m = Money::of($this->usdt, '1');
        foreach ([[$this->usdt, '1'], [$this->bdt, '0'], [$this->bdt, '-1'], [$this->bdt, '1e2']] as [$to, $rate]) {
            try {
                $m->convertTo($to, $rate);
                $this->fail("accepted {$rate}");
            } catch (MoneyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Group('AT-M01-02')]
    public function test_token_decimals_in_conversion(): void
    {
        $eth = AssetId::of('ETH:native', 18);
        $q = CustomerQuote::create(
            Rate::of($eth, $this->usdt, '3000.123456', '3000.123457', 's', $this->t0),
            Direction::SELL,
            Money::ofMinorUnits($eth, '1000000000000000001'),
            RoundingMode::FLOOR,
            $this->t0,
            10
        );
        $this->assertSame('3000.123456', $q->quoteAmount->toString());
        $this->assertSame('3000.123456000000003000123456', $q->rounding->exact->toExactString());
    }
}
