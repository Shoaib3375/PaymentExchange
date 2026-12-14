<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\CountryCodeNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('private-send')]
class CountryCodeNormalizerTest extends TestCase
{
    private function n(?string $v): ?string
    {
        return (new CountryCodeNormalizer)->normalize($v);
    }

    public static function accepted(): array
    {
        return [
            'alpha-2 upper' => ['BD', 'BD'],
            'alpha-2 lower' => ['bd', 'BD'],
            'alpha-2 mixed' => ['Bd', 'BD'],
            'alpha-2 padded' => [' bd ', 'BD'],
            'uk alias' => ['UK', 'GB'],
            'name' => ['Bangladesh', 'BD'],
            'name upper padded' => ['  BANGLADESH  ', 'BD'],
            'name lower' => ['bangladesh', 'BD'],
            'united states' => ['United States', 'US'],
            'united states of america' => ['united states of america', 'US'],
            'usa alpha-3' => ['USA', 'US'],
            'usa dotted' => ['U.S.A.', 'US'],
            'america' => ['America', 'US'],
            'united kingdom' => ['United Kingdom', 'GB'],
            'great britain' => ['Great Britain', 'GB'],
            'gbr' => ['GBR', 'GB'],
            'bgd' => ['BGD', 'BD'],
            'bgd lower' => ['bgd', 'BD'],
            'russia' => ['Russia', 'RU'],
            'south korea' => ['South Korea', 'KR'],
            'north korea' => ['North Korea', 'KP'],
            'iran' => ['Iran', 'IR'],
            'syria' => ['Syria', 'SY'],
            'vietnam' => ['Vietnam', 'VN'],
            'ivory coast' => ['Ivory Coast', 'CI'],
            'cote accent' => ["Côte d'Ivoire", 'CI'],
            'cote curly apostrophe' => ['Cote d’Ivoire', 'CI'],
            'cote spaces lower' => ["côte  d'ivoire", 'CI'],
            'czech republic' => ['Czech Republic', 'CZ'],
            'czechia' => ['Czechia', 'CZ'],
            'turkey' => ['Turkey', 'TR'],
            'turkiye accent' => ['Türkiye', 'TR'],
            'uae' => ['UAE', 'AE'],
            'tabs and spaces' => ["United\t \t States", 'US'],
            'nbsp' => ["United\u{00A0}States", 'US'],
            'the prefix' => ['The Gambia', 'GM'],
            'ampersand' => ['Antigua & Barbuda', 'AG'],
            'hyphen' => ['Guinea-Bissau', 'GW'],
            'parentheses' => ['Korea (Republic of)', 'KR'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_accepts(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->n($input));
    }

    public static function rejected(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'blank' => ['   '],
            'XX' => ['XX'],
            'xx' => ['xx'],
            'T1' => ['T1'],
            'ZZ unassigned' => ['ZZ'],
            'AA unassigned' => ['AA'],
            'atlantis' => ['Atlantis'],
            'digit' => ['1'],
            'alpha-3 plus digit' => ['US1'],
            'unknown alpha-3' => ['ZZZ'],
            'narnia' => ['United Narnia'],
            'long' => [str_repeat('a', 200)],
            'sql' => ['Bangladesh; DROP TABLE'],
            'nul byte' => ["Bangladesh\0"],
            'invalid utf-8' => ["Bangladesh\xC3\x28"],
            'ambiguous virgin islands' => ['Virgin Islands'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_rejects(?string $input): void
    {
        $this->assertNull($this->n($input));
    }

    public function test_every_official_name_and_code_round_trips(): void
    {
        $names = CountryCodeNormalizer::officialNames();
        $this->assertCount(249, $names);
        $seen = [];
        foreach ($names as $code => $name) {
            $this->assertSame($code, $this->n($name), $name);
            $this->assertSame($code, $this->n($code), $code);
            $seen[$this->n($name)] = true;
        }
        $this->assertCount(249, $seen);
    }

    public function test_every_alpha3_code_round_trips(): void
    {
        $count = 0;
        foreach (self::alpha3Map() as $a3 => $a2) {
            $this->assertSame($a2, $this->n($a3), $a3);
            $count++;
        }
        $this->assertSame(249, $count);
    }

    public function test_name_table_has_no_collisions(): void
    {
        $this->assertSame([], CountryCodeNormalizer::collisions());
    }

    /** @return array<string, string> */
    private static function alpha3Map(): array
    {
        $table = (new \ReflectionClassConstant(CountryCodeNormalizer::class, 'COUNTRIES'))->getValue();
        $out = [];
        foreach ($table as $a2 => [$a3]) {
            $out[$a3] = $a2;
        }

        return $out;
    }
}
