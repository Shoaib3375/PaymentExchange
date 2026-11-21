<?php

namespace Tests\Unit\Money;

use App\Domain\Money\AssetId;
use App\Domain\Money\Exceptions\AssetMismatchException;
use App\Domain\Money\Exceptions\InvalidAmountException;
use App\Domain\Money\Exceptions\MoneyException;
use App\Domain\Money\Money;
use App\Domain\Money\RoundingMode;
use App\Domain\Money\RoundingPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * FE-M01 part A. Traceability: AT-M01-01 (Money), AT-M01-02 (rounding),
 * AT-M01-03 (strict decimal strings), AT-M01-09 (assets never mixed, unit level).
 * Pure unit tests: no database, no Laravel container.
 */
class MoneyTest extends TestCase
{
    private AssetId $bdt;
    private AssetId $usdtTron;
    private AssetId $usdtEth;
    private AssetId $eth;

    protected function setUp(): void
    {
        $this->bdt = AssetId::of('fiat:BDT', 2);
        $this->usdtTron = AssetId::of('TRON:TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 6);
        $this->usdtEth = AssetId::of('ETH:0xdac17f958d2ee523a2206206994597c13d831ec7', 6);
        $this->eth = AssetId::of('ETH:native', 18);
    }

    // ── AT-M01-01 ────────────────────────────────────────────────────────────

    #[Group('AT-M01-01')]
    public function test_canonical_string_round_trip_and_scale(): void
    {
        $this->assertSame('10.50', Money::of($this->bdt, '10.5')->toString());
        $this->assertSame('0.00', Money::zero($this->bdt)->toString());
        $this->assertSame('7', Money::of(AssetId::of('X:native', 0), '7')->toString());
        $this->assertSame('1.000000000000000001', Money::of($this->eth, '1.000000000000000001')->toString());
    }

    #[Group('AT-M01-01')]
    public function test_add_subtract_exact(): void
    {
        $a = Money::of($this->bdt, '0.10');
        $b = Money::of($this->bdt, '0.20');
        $this->assertSame('0.30', $a->add($b)->toString());
        $this->assertSame('-0.10', $a->subtract($b)->toString());
    }

    #[Group('AT-M01-01')]
    public function test_large_integers_and_token_decimals(): void
    {
        $big = Money::of($this->eth, '123456789012345678901234567890.123456789012345678');
        $this->assertSame('123456789012345678901234567891.123456789012345678', $big->add(Money::of($this->eth, '1'))->toString());

        // 1 ETH in wei, and a value above PHP_INT_MAX in base units
        $this->assertSame('1.000000000000000000', Money::ofMinorUnits($this->eth, '1000000000000000000')->toString());
        $huge = Money::ofMinorUnits($this->eth, '99999999999999999999999999999999');
        $this->assertSame('99999999999999999999999999999999', $huge->toMinorUnits());
        $this->assertSame('99999999999999.999999999999999999', $huge->toString());

        // USDT, 6 decimals
        $this->assertSame('1.234567', Money::ofMinorUnits($this->usdtTron, '1234567')->toString());
        $this->assertSame('1234567', Money::of($this->usdtTron, '1.234567')->toMinorUnits());
    }

    #[Group('AT-M01-01')]
    public function test_property_add_then_subtract_is_identity(): void
    {
        mt_srand(20260101);
        for ($i = 0; $i < 300; $i++) {
            $asset = [$this->bdt, $this->usdtTron, $this->eth][$i % 3];
            $a = Money::of($asset, $this->randomAmount($asset->decimals));
            $b = Money::of($asset, $this->randomAmount($asset->decimals));
            $this->assertTrue($a->add($b)->subtract($b)->equals($a), "a+b-b=a failed at iteration {$i}");
            $this->assertSame(0, $a->add($b)->compareTo($b->add($a)), 'addition must commute');
        }
    }

    #[Group('AT-M01-01')]
    public function test_property_allocate_conserves_total(): void
    {
        mt_srand(77);
        for ($i = 0; $i < 300; $i++) {
            $asset = [$this->bdt, $this->usdtTron, $this->eth][$i % 3];
            $total = Money::of($asset, $this->randomAmount($asset->decimals));
            $weights = [];
            for ($w = 0, $n = mt_rand(1, 7); $w < $n; $w++) {
                $weights[] = mt_rand(0, 1000);
            }
            if (array_sum($weights) === 0) {
                $weights[0] = 1;
            }
            $parts = $total->allocate($weights);
            $sum = Money::zero($asset);
            foreach ($parts as $part) {
                $sum = $sum->add($part);
            }
            $this->assertTrue($sum->equals($total), "split conservation failed at iteration {$i}");
            $this->assertCount(count($weights), $parts);
        }
    }

    #[Group('AT-M01-01')]
    public function test_allocate_golden_cases(): void
    {
        $parts = Money::of($this->bdt, '100.00')->allocate([1, 1, 1]);
        $this->assertSame(['33.34', '33.33', '33.33'], array_map(fn (Money $m) => $m->toString(), $parts));

        $parts = Money::of($this->bdt, '-0.05')->allocate([3, 7]);
        $this->assertSame(['-0.02', '-0.03'], array_map(fn (Money $m) => $m->toString(), $parts));

        $parts = Money::of($this->bdt, '5.00')->allocate([0, 1]);
        $this->assertSame(['0.00', '5.00'], array_map(fn (Money $m) => $m->toString(), $parts));
    }

    #[Group('AT-M01-01')]
    public function test_allocate_rejects_bad_weights(): void
    {
        $this->expectException(MoneyException::class);
        Money::of($this->bdt, '1.00')->allocate([0, 0]);
    }

    #[Group('AT-M01-01')]
    public function test_no_float_input_accepted(): void
    {
        foreach ([0.1, 1, true, null, ['1']] as $bad) {
            try {
                Money::of($this->bdt, $bad);
                $this->fail('Non-string input must be rejected: '.get_debug_type($bad));
            } catch (InvalidAmountException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidAmountException::class);
        Money::of($this->bdt, '1')->multiply('0.1')->multiply('1e2');
    }

    #[Group('AT-M01-01')]
    public function test_money_source_contains_no_float_casts(): void
    {
        foreach (glob(dirname(__DIR__, 3).'/app/Domain/Money/{,Fx/}*.php', GLOB_BRACE) as $file) {
            $code = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\(float\)|floatval|\(double\)|number_format|: float\b|float \$/', $code, basename($file));
        }
    }

    #[Group('AT-M01-01')]
    public function test_compare_and_sign(): void
    {
        $one = Money::of($this->bdt, '1.00');
        $two = Money::of($this->bdt, '2.00');
        $this->assertTrue($one->lessThan($two));
        $this->assertTrue($two->greaterThan($one));
        $this->assertTrue($one->equals(Money::of($this->bdt, '1')));
        $this->assertTrue($one->negate()->isNegative());
        $this->assertTrue($one->negate()->abs()->equals($one));
        $this->assertTrue(Money::zero($this->bdt)->isZero());
        $this->assertFalse(Money::zero($this->bdt)->isPositive());
    }

    // ── AT-M01-01 / AT-M01-09: asset mismatch ────────────────────────────────

    #[Group('AT-M01-01')]
    #[Group('AT-M01-09')]
    public function test_different_assets_are_rejected_everywhere(): void
    {
        $tron = Money::of($this->usdtTron, '1');
        $eth = Money::of($this->usdtEth, '1');

        foreach ([
            fn () => $tron->add($eth),
            fn () => $tron->subtract($eth),
            fn () => $tron->compareTo($eth),
            fn () => $tron->greaterThan($eth),
        ] as $i => $op) {
            try {
                $op();
                $this->fail("operation {$i} accepted two different assets");
            } catch (AssetMismatchException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertFalse($tron->equals($eth), 'equal numbers of different assets are not equal');
    }

    #[Group('AT-M01-01')]
    public function test_same_key_different_decimals_is_a_mismatch(): void
    {
        $this->expectException(AssetMismatchException::class);
        Money::of(AssetId::of('X:1', 6), '1')->add(Money::of(AssetId::of('X:1', 8), '1'));
    }

    // ── AT-M01-03 strict decimal strings ─────────────────────────────────────

    /** @return array<string, array{mixed}> */
    public static function invalidAmounts(): array
    {
        return [
            'exponent' => ['1e3'],
            'upper exponent' => ['1E-2'],
            'plus sign' => ['+1'],
            'leading zero' => ['01'],
            'double zero' => ['00.5'],
            'trailing dot' => ['1.'],
            'leading dot' => ['.5'],
            'comma' => ['1,5'],
            'thousands' => ['1,000.00'],
            'space' => [' 1'],
            'trailing space' => ['1 '],
            'newline' => ["1\n"],
            'empty' => [''],
            'word' => ['abc'],
            'hex' => ['0x10'],
            'nan' => ['NaN'],
            'inf' => ['INF'],
            'double minus' => ['--1'],
            'two dots' => ['1.2.3'],
            'over precision' => ['0.001'],
            'over precision zeros' => ['1.000'],
            'unicode digit' => ["\u{0661}"],
            'float' => [1.5],
            'int' => [5],
            'null' => [null],
        ];
    }

    #[Group('AT-M01-03')]
    #[DataProvider('invalidAmounts')]
    public function test_strict_validator_rejects(mixed $value): void
    {
        $this->expectException(InvalidAmountException::class);
        Money::of($this->bdt, $value);
    }

    #[Group('AT-M01-03')]
    public function test_negative_allowed_for_money_but_not_when_disabled(): void
    {
        $this->assertSame('-1.50', Money::of($this->bdt, '-1.5')->toString());
        $this->assertFalse(\App\Domain\Money\DecimalString::isValid('-1', null, false));
        $this->assertTrue(\App\Domain\Money\DecimalString::isValid('0.000000000000000001', 18));
        $this->assertFalse(\App\Domain\Money\DecimalString::isValid('0.0000000000000000001', 18));
    }

    // ── AT-M01-02 rounding ───────────────────────────────────────────────────

    /** @return array<string, array{string, string, string}> mode, input, expected (scale 2) */
    public static function roundingGolden(): array
    {
        $cases = [];
        $table = [
            // input      HALF_UP  HALF_EVEN FLOOR   CEILING
            ['0.004', '0.00', '0.00', '0.00', '0.01'],
            ['0.005', '0.01', '0.00', '0.00', '0.01'],
            ['0.006', '0.01', '0.01', '0.00', '0.01'],
            ['0.015', '0.02', '0.02', '0.01', '0.02'],
            ['0.025', '0.03', '0.02', '0.02', '0.03'],
            ['0.035', '0.04', '0.04', '0.03', '0.04'],
            ['1.000', '1.00', '1.00', '1.00', '1.00'],
            ['-0.004', '0.00', '0.00', '-0.01', '0.00'],
            ['-0.005', '-0.01', '0.00', '-0.01', '0.00'],
            ['-0.015', '-0.02', '-0.02', '-0.02', '-0.01'],
            ['-0.025', '-0.03', '-0.02', '-0.03', '-0.02'],
            ['2.675', '2.68', '2.68', '2.67', '2.68'],
            ['999999999999999.995', '1000000000000000.00', '1000000000000000.00', '999999999999999.99', '1000000000000000.00'],
        ];
        foreach ($table as [$in, $hu, $he, $fl, $ce]) {
            $cases["HALF_UP {$in}"] = ['HALF_UP', $in, $hu];
            $cases["HALF_EVEN {$in}"] = ['HALF_EVEN', $in, $he];
            $cases["FLOOR {$in}"] = ['FLOOR', $in, $fl];
            $cases["CEILING {$in}"] = ['CEILING', $in, $ce];
        }

        return $cases;
    }

    #[Group('AT-M01-02')]
    #[DataProvider('roundingGolden')]
    public function test_rounding_golden_boundaries(string $mode, string $input, string $expected): void
    {
        // Build an intermediate amount of $input at scale 3 (or its own scale) via multiply(1).
        $exact = Money::ofExact($this->bdt, $input);
        $result = $exact->round(RoundingMode::from($mode), 'golden');

        $this->assertSame($expected, $result->money->toString());
        // residual = exact - rounded, recorded exactly
        $this->assertTrue($result->adjustment->residual->add($result->money)->equals($exact));
        $this->assertSame($mode, $result->adjustment->mode->value);
        $this->assertSame('golden', $result->adjustment->operation);
    }

    #[Group('AT-M01-02')]
    public function test_adjustment_is_zero_when_nothing_is_lost_and_exact_otherwise(): void
    {
        $clean = Money::of($this->bdt, '1.25')->round(RoundingMode::HALF_UP);
        $this->assertTrue($clean->adjustment->isZero());

        $lossy = Money::of($this->bdt, '1.00')->divide('3', RoundingMode::FLOOR)->round(RoundingMode::FLOOR, 'split');
        $this->assertSame('0.33', $lossy->money->toString());
        $this->assertSame('0.003333333333333333', $lossy->adjustment->residual->toExactString());
        $this->assertFalse($lossy->adjustment->isZero());
        $this->assertSame(
            ['operation' => 'split', 'mode' => 'FLOOR', 'asset_key' => 'fiat:BDT', 'exact' => '0.333333333333333333', 'rounded' => '0.33', 'residual' => '0.003333333333333333'],
            $lossy->adjustment->toArray()
        );
    }

    #[Group('AT-M01-02')]
    public function test_intermediate_precision_is_kept_until_round(): void
    {
        // (10.00 * 1/3) * 3 rounded once = 10.00, whereas rounding at each step gives 9.99.
        $third = Money::of($this->bdt, '10.00')->divide('3');
        $this->assertFalse($third->isRounded());
        $this->assertSame('9.99', $third->round(RoundingMode::FLOOR)->money->multiply('3')->toString());
        $this->assertSame('9.999999999999999999', $third->multiply('3')->toExactString());
        $this->assertSame('10.00', $third->multiply('3')->round(RoundingMode::HALF_UP)->money->toString());
    }

    #[Group('AT-M01-02')]
    public function test_intermediate_amount_cannot_be_serialized(): void
    {
        $this->expectException(MoneyException::class);
        Money::of($this->bdt, '1.00')->multiply('0.333')->toString();
    }

    #[Group('AT-M01-02')]
    public function test_policy_default_is_floor_and_overrides_resolve_most_specific_first(): void
    {
        $default = new RoundingPolicy();
        $this->assertSame(RoundingMode::FLOOR, $default->resolve('quote', 'fiat:BDT'));

        $policy = new RoundingPolicy(RoundingMode::FLOOR, [
            'quote' => RoundingMode::HALF_UP,
            'quote|fiat:BDT' => RoundingMode::CEILING,
            'fee' => RoundingMode::HALF_EVEN,
        ]);
        $this->assertSame(RoundingMode::CEILING, $policy->resolve('quote', 'fiat:BDT'));
        $this->assertSame(RoundingMode::HALF_UP, $policy->resolve('quote', 'ETH:native'));
        $this->assertSame(RoundingMode::HALF_EVEN, $policy->resolve('fee'));
        $this->assertSame(RoundingMode::FLOOR, $policy->resolve('withdrawal'));

        $this->assertSame('0.01', Money::ofExact($this->bdt, '0.001')->roundWith($policy, 'quote')->money->toString());
        $this->assertSame('0.00', Money::ofExact($this->bdt, '0.001')->roundWith($policy, 'withdrawal')->money->toString());
    }

    #[Group('AT-M01-02')]
    public function test_overrides_are_disabled_by_default_via_flag(): void
    {
        $config = ['rounding_policies' => false, 'default_rounding_mode' => 'FLOOR', 'rounding_overrides' => ['quote' => 'HALF_UP']];
        $this->assertSame(RoundingMode::FLOOR, RoundingPolicy::fromConfig($config)->resolve('quote'));

        $config['rounding_policies'] = true;
        $this->assertSame(RoundingMode::HALF_UP, RoundingPolicy::fromConfig($config)->resolve('quote'));
    }

    #[Group('AT-M01-02')]
    public function test_floor_matches_truncation_for_positive_values(): void
    {
        mt_srand(5);
        for ($i = 0; $i < 200; $i++) {
            $raw = (string) mt_rand(0, 999999999);
            $frac = str_pad((string) mt_rand(0, 999999), 6, '0', STR_PAD_LEFT);
            $exactStr = $raw.'.'.$frac;
            $expected = $raw.'.'.substr($frac, 0, 2);
            $this->assertSame(
                $expected,
                Money::ofExact($this->bdt, $exactStr)->round(RoundingMode::FLOOR)->money->toString(),
                $exactStr
            );
        }
    }

    #[Group('AT-M01-02')]
    public function test_division_rejects_zero_and_low_scale(): void
    {
        $m = Money::of($this->bdt, '1.00');
        try {
            $m->divide('0');
            $this->fail('division by zero accepted');
        } catch (MoneyException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(MoneyException::class);
        $m->divide('3', RoundingMode::FLOOR, 1);
    }

    // ── Serialization ────────────────────────────────────────────────────────

    #[Group('AT-M01-01')]
    #[Group('AT-M01-03')]
    public function test_array_and_json_serialization_round_trip(): void
    {
        $m = Money::of($this->usdtTron, '12.5');
        $this->assertSame(['amount' => '12.500000', 'asset' => $this->usdtTron->key, 'decimals' => 6], $m->toArray());
        $this->assertSame('{"amount":"12.500000","asset":"'.$this->usdtTron->key.'","decimals":6}', json_encode($m));
        $this->assertTrue(Money::fromArray($m->toArray())->equals($m));
        $this->assertSame('12.500000', (string) $m);
    }

    #[Group('AT-M01-03')]
    public function test_from_array_rejects_float_amounts_and_missing_keys(): void
    {
        foreach ([
            ['amount' => 1.5, 'asset' => 'fiat:BDT', 'decimals' => 2],
            ['amount' => '1.00', 'asset' => 'fiat:BDT'],
            ['amount' => '1.00', 'asset' => 'fiat:BDT', 'decimals' => '2'],
        ] as $bad) {
            try {
                Money::fromArray($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (MoneyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Group('AT-M01-01')]
    public function test_minor_units_validation(): void
    {
        foreach (['1.5', '01', '1e3', '', 'x'] as $bad) {
            try {
                Money::ofMinorUnits($this->usdtTron, $bad);
                $this->fail("accepted {$bad}");
            } catch (InvalidAmountException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('-0.000001', Money::ofMinorUnits($this->usdtTron, '-1')->toString());
    }

    #[Group('AT-M01-01')]
    public function test_asset_id_validation(): void
    {
        foreach ([['', 2], ['has space', 2], ['x', -1], ['x', 37]] as [$key, $dec]) {
            try {
                AssetId::of($key, $dec);
                $this->fail("accepted {$key}/{$dec}");
            } catch (MoneyException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue(AssetId::of('a', 2)->equals(AssetId::of('a', 2)));
        $this->assertFalse(AssetId::of('a', 2)->equals(AssetId::of('A', 2)));
    }

    /** Random canonical amount with exactly $decimals places (integer-built, no floats). */
    private function randomAmount(int $decimals): string
    {
        $int = (string) mt_rand(0, 999999999).mt_rand(0, 999999999);
        $int = ltrim($int, '0') ?: '0';
        if (mt_rand(0, 9) === 0) {
            $int = '0';
        }
        if ($decimals === 0) {
            return $int;
        }
        $frac = '';
        for ($i = 0; $i < $decimals; $i++) {
            $frac .= (string) mt_rand(0, 9);
        }

        return $int.'.'.$frac;
    }
}
