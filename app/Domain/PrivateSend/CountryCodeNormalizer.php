<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

/**
 * Turns a declared country value into an upper-case ISO 3166-1 alpha-2 code for Private Send.
 *
 * Accepts an alpha-2 code, an alpha-3 code or an English country name or common alias. Anything else, including the
 * pseudo codes XX and T1 and codes that are not assigned, returns null so the caller denies (fail closed).
 * Static table on purpose: no ext-intl or other dependency. Private Send only; not shared with JurisdictionService.
 */
final class CountryCodeNormalizer
{
    private const MAX_LENGTH = 100;

    private const PSEUDO_CODES = ['XX', 'T1'];

    /** Common entries that look like alpha-2 codes but are not ISO codes. */
    private const CODE_ALIASES = ['UK' => 'GB'];

    private const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a',
        'ç' => 'c', 'č' => 'c', 'ć' => 'c', 'ğ' => 'g', 'ı' => 'i',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ł' => 'l', 'ñ' => 'n',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o',
        'š' => 's', 'ş' => 's', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'ž' => 'z',
    ];

    /** alpha-2 => [alpha-3, [official English name, aliases...]] */
    private const COUNTRIES = [
        'AF' => ['AFG', ['Afghanistan']],
        'AX' => ['ALA', ['Åland Islands', 'Aland Islands', 'Aland']],
        'AL' => ['ALB', ['Albania']],
        'DZ' => ['DZA', ['Algeria']],
        'AS' => ['ASM', ['American Samoa']],
        'AD' => ['AND', ['Andorra']],
        'AO' => ['AGO', ['Angola']],
        'AI' => ['AIA', ['Anguilla']],
        'AQ' => ['ATA', ['Antarctica']],
        'AG' => ['ATG', ['Antigua and Barbuda', 'Antigua']],
        'AR' => ['ARG', ['Argentina']],
        'AM' => ['ARM', ['Armenia']],
        'AW' => ['ABW', ['Aruba']],
        'AU' => ['AUS', ['Australia']],
        'AT' => ['AUT', ['Austria']],
        'AZ' => ['AZE', ['Azerbaijan']],
        'BS' => ['BHS', ['Bahamas', 'The Bahamas']],
        'BH' => ['BHR', ['Bahrain']],
        'BD' => ['BGD', ['Bangladesh']],
        'BB' => ['BRB', ['Barbados']],
        'BY' => ['BLR', ['Belarus']],
        'BE' => ['BEL', ['Belgium']],
        'BZ' => ['BLZ', ['Belize']],
        'BJ' => ['BEN', ['Benin']],
        'BM' => ['BMU', ['Bermuda']],
        'BT' => ['BTN', ['Bhutan']],
        'BO' => ['BOL', ['Bolivia (Plurinational State of)', 'Bolivia']],
        'BQ' => ['BES', ['Bonaire, Sint Eustatius and Saba']],
        'BA' => ['BIH', ['Bosnia and Herzegovina', 'Bosnia']],
        'BW' => ['BWA', ['Botswana']],
        'BV' => ['BVT', ['Bouvet Island']],
        'BR' => ['BRA', ['Brazil']],
        'IO' => ['IOT', ['British Indian Ocean Territory']],
        'BN' => ['BRN', ['Brunei Darussalam', 'Brunei']],
        'BG' => ['BGR', ['Bulgaria']],
        'BF' => ['BFA', ['Burkina Faso']],
        'BI' => ['BDI', ['Burundi']],
        'CV' => ['CPV', ['Cabo Verde', 'Cape Verde']],
        'KH' => ['KHM', ['Cambodia']],
        'CM' => ['CMR', ['Cameroon']],
        'CA' => ['CAN', ['Canada']],
        'KY' => ['CYM', ['Cayman Islands']],
        'CF' => ['CAF', ['Central African Republic']],
        'TD' => ['TCD', ['Chad']],
        'CL' => ['CHL', ['Chile']],
        'CN' => ['CHN', ['China']],
        'CX' => ['CXR', ['Christmas Island']],
        'CC' => ['CCK', ['Cocos (Keeling) Islands', 'Cocos Islands']],
        'CO' => ['COL', ['Colombia']],
        'KM' => ['COM', ['Comoros']],
        'CG' => ['COG', ['Congo', 'Republic of the Congo', 'Congo-Brazzaville']],
        'CD' => ['COD', ['Congo (Democratic Republic of the)', 'Democratic Republic of the Congo', 'DR Congo', 'DRC', 'Congo-Kinshasa']],
        'CK' => ['COK', ['Cook Islands']],
        'CR' => ['CRI', ['Costa Rica']],
        'CI' => ['CIV', ['Côte d\'Ivoire', 'Ivory Coast']],
        'HR' => ['HRV', ['Croatia']],
        'CU' => ['CUB', ['Cuba']],
        'CW' => ['CUW', ['Curaçao']],
        'CY' => ['CYP', ['Cyprus']],
        'CZ' => ['CZE', ['Czechia', 'Czech Republic']],
        'DK' => ['DNK', ['Denmark']],
        'DJ' => ['DJI', ['Djibouti']],
        'DM' => ['DMA', ['Dominica']],
        'DO' => ['DOM', ['Dominican Republic']],
        'EC' => ['ECU', ['Ecuador']],
        'EG' => ['EGY', ['Egypt']],
        'SV' => ['SLV', ['El Salvador']],
        'GQ' => ['GNQ', ['Equatorial Guinea']],
        'ER' => ['ERI', ['Eritrea']],
        'EE' => ['EST', ['Estonia']],
        'SZ' => ['SWZ', ['Eswatini', 'Swaziland']],
        'ET' => ['ETH', ['Ethiopia']],
        'FK' => ['FLK', ['Falkland Islands (Malvinas)', 'Falkland Islands']],
        'FO' => ['FRO', ['Faroe Islands']],
        'FJ' => ['FJI', ['Fiji']],
        'FI' => ['FIN', ['Finland']],
        'FR' => ['FRA', ['France']],
        'GF' => ['GUF', ['French Guiana']],
        'PF' => ['PYF', ['French Polynesia']],
        'TF' => ['ATF', ['French Southern Territories']],
        'GA' => ['GAB', ['Gabon']],
        'GM' => ['GMB', ['Gambia', 'The Gambia']],
        'GE' => ['GEO', ['Georgia']],
        'DE' => ['DEU', ['Germany']],
        'GH' => ['GHA', ['Ghana']],
        'GI' => ['GIB', ['Gibraltar']],
        'GR' => ['GRC', ['Greece']],
        'GL' => ['GRL', ['Greenland']],
        'GD' => ['GRD', ['Grenada']],
        'GP' => ['GLP', ['Guadeloupe']],
        'GU' => ['GUM', ['Guam']],
        'GT' => ['GTM', ['Guatemala']],
        'GG' => ['GGY', ['Guernsey']],
        'GN' => ['GIN', ['Guinea']],
        'GW' => ['GNB', ['Guinea-Bissau']],
        'GY' => ['GUY', ['Guyana']],
        'HT' => ['HTI', ['Haiti']],
        'HM' => ['HMD', ['Heard Island and McDonald Islands']],
        'VA' => ['VAT', ['Holy See', 'Vatican City', 'Vatican']],
        'HN' => ['HND', ['Honduras']],
        'HK' => ['HKG', ['Hong Kong']],
        'HU' => ['HUN', ['Hungary']],
        'IS' => ['ISL', ['Iceland']],
        'IN' => ['IND', ['India']],
        'ID' => ['IDN', ['Indonesia']],
        'IR' => ['IRN', ['Iran (Islamic Republic of)', 'Iran']],
        'IQ' => ['IRQ', ['Iraq']],
        'IE' => ['IRL', ['Ireland']],
        'IM' => ['IMN', ['Isle of Man']],
        'IL' => ['ISR', ['Israel']],
        'IT' => ['ITA', ['Italy']],
        'JM' => ['JAM', ['Jamaica']],
        'JP' => ['JPN', ['Japan']],
        'JE' => ['JEY', ['Jersey']],
        'JO' => ['JOR', ['Jordan']],
        'KZ' => ['KAZ', ['Kazakhstan']],
        'KE' => ['KEN', ['Kenya']],
        'KI' => ['KIR', ['Kiribati']],
        'KP' => ['PRK', ['Korea (Democratic People\'s Republic of)', 'North Korea']],
        'KR' => ['KOR', ['Korea (Republic of)', 'South Korea', 'Republic of Korea']],
        'KW' => ['KWT', ['Kuwait']],
        'KG' => ['KGZ', ['Kyrgyzstan', 'Kyrgyz Republic']],
        'LA' => ['LAO', ['Lao People\'s Democratic Republic', 'Laos']],
        'LV' => ['LVA', ['Latvia']],
        'LB' => ['LBN', ['Lebanon']],
        'LS' => ['LSO', ['Lesotho']],
        'LR' => ['LBR', ['Liberia']],
        'LY' => ['LBY', ['Libya']],
        'LI' => ['LIE', ['Liechtenstein']],
        'LT' => ['LTU', ['Lithuania']],
        'LU' => ['LUX', ['Luxembourg']],
        'MO' => ['MAC', ['Macao', 'Macau']],
        'MG' => ['MDG', ['Madagascar']],
        'MW' => ['MWI', ['Malawi']],
        'MY' => ['MYS', ['Malaysia']],
        'MV' => ['MDV', ['Maldives']],
        'ML' => ['MLI', ['Mali']],
        'MT' => ['MLT', ['Malta']],
        'MH' => ['MHL', ['Marshall Islands']],
        'MQ' => ['MTQ', ['Martinique']],
        'MR' => ['MRT', ['Mauritania']],
        'MU' => ['MUS', ['Mauritius']],
        'YT' => ['MYT', ['Mayotte']],
        'MX' => ['MEX', ['Mexico']],
        'FM' => ['FSM', ['Micronesia (Federated States of)', 'Micronesia']],
        'MD' => ['MDA', ['Moldova (Republic of)', 'Moldova']],
        'MC' => ['MCO', ['Monaco']],
        'MN' => ['MNG', ['Mongolia']],
        'ME' => ['MNE', ['Montenegro']],
        'MS' => ['MSR', ['Montserrat']],
        'MA' => ['MAR', ['Morocco']],
        'MZ' => ['MOZ', ['Mozambique']],
        'MM' => ['MMR', ['Myanmar', 'Burma']],
        'NA' => ['NAM', ['Namibia']],
        'NR' => ['NRU', ['Nauru']],
        'NP' => ['NPL', ['Nepal']],
        'NL' => ['NLD', ['Netherlands', 'Netherlands (Kingdom of the)', 'Holland']],
        'NC' => ['NCL', ['New Caledonia']],
        'NZ' => ['NZL', ['New Zealand']],
        'NI' => ['NIC', ['Nicaragua']],
        'NE' => ['NER', ['Niger']],
        'NG' => ['NGA', ['Nigeria']],
        'NU' => ['NIU', ['Niue']],
        'NF' => ['NFK', ['Norfolk Island']],
        'MK' => ['MKD', ['North Macedonia', 'Macedonia']],
        'MP' => ['MNP', ['Northern Mariana Islands']],
        'NO' => ['NOR', ['Norway']],
        'OM' => ['OMN', ['Oman']],
        'PK' => ['PAK', ['Pakistan']],
        'PW' => ['PLW', ['Palau']],
        'PS' => ['PSE', ['Palestine, State of', 'State of Palestine', 'Palestine']],
        'PA' => ['PAN', ['Panama']],
        'PG' => ['PNG', ['Papua New Guinea']],
        'PY' => ['PRY', ['Paraguay']],
        'PE' => ['PER', ['Peru']],
        'PH' => ['PHL', ['Philippines']],
        'PN' => ['PCN', ['Pitcairn', 'Pitcairn Islands']],
        'PL' => ['POL', ['Poland']],
        'PT' => ['PRT', ['Portugal']],
        'PR' => ['PRI', ['Puerto Rico']],
        'QA' => ['QAT', ['Qatar']],
        'RE' => ['REU', ['Réunion']],
        'RO' => ['ROU', ['Romania']],
        'RU' => ['RUS', ['Russian Federation', 'Russia']],
        'RW' => ['RWA', ['Rwanda']],
        'BL' => ['BLM', ['Saint Barthélemy', 'St Barthelemy']],
        'SH' => ['SHN', ['Saint Helena, Ascension and Tristan da Cunha', 'Saint Helena']],
        'KN' => ['KNA', ['Saint Kitts and Nevis', 'St Kitts and Nevis', 'St Kitts']],
        'LC' => ['LCA', ['Saint Lucia', 'St Lucia']],
        'MF' => ['MAF', ['Saint Martin (French part)', 'Saint Martin']],
        'PM' => ['SPM', ['Saint Pierre and Miquelon']],
        'VC' => ['VCT', ['Saint Vincent and the Grenadines', 'St Vincent and the Grenadines', 'St Vincent']],
        'WS' => ['WSM', ['Samoa']],
        'SM' => ['SMR', ['San Marino']],
        'ST' => ['STP', ['Sao Tome and Principe']],
        'SA' => ['SAU', ['Saudi Arabia']],
        'SN' => ['SEN', ['Senegal']],
        'RS' => ['SRB', ['Serbia']],
        'SC' => ['SYC', ['Seychelles']],
        'SL' => ['SLE', ['Sierra Leone']],
        'SG' => ['SGP', ['Singapore']],
        'SX' => ['SXM', ['Sint Maarten (Dutch part)', 'Sint Maarten']],
        'SK' => ['SVK', ['Slovakia']],
        'SI' => ['SVN', ['Slovenia']],
        'SB' => ['SLB', ['Solomon Islands']],
        'SO' => ['SOM', ['Somalia']],
        'ZA' => ['ZAF', ['South Africa']],
        'GS' => ['SGS', ['South Georgia and the South Sandwich Islands']],
        'SS' => ['SSD', ['South Sudan']],
        'ES' => ['ESP', ['Spain']],
        'LK' => ['LKA', ['Sri Lanka']],
        'SD' => ['SDN', ['Sudan']],
        'SR' => ['SUR', ['Suriname']],
        'SJ' => ['SJM', ['Svalbard and Jan Mayen']],
        'SE' => ['SWE', ['Sweden']],
        'CH' => ['CHE', ['Switzerland']],
        'SY' => ['SYR', ['Syrian Arab Republic', 'Syria']],
        'TW' => ['TWN', ['Taiwan (Province of China)', 'Taiwan']],
        'TJ' => ['TJK', ['Tajikistan']],
        'TZ' => ['TZA', ['Tanzania, United Republic of', 'Tanzania']],
        'TH' => ['THA', ['Thailand']],
        'TL' => ['TLS', ['Timor-Leste', 'East Timor']],
        'TG' => ['TGO', ['Togo']],
        'TK' => ['TKL', ['Tokelau']],
        'TO' => ['TON', ['Tonga']],
        'TT' => ['TTO', ['Trinidad and Tobago']],
        'TN' => ['TUN', ['Tunisia']],
        'TR' => ['TUR', ['Türkiye', 'Turkey']],
        'TM' => ['TKM', ['Turkmenistan']],
        'TC' => ['TCA', ['Turks and Caicos Islands']],
        'TV' => ['TUV', ['Tuvalu']],
        'UG' => ['UGA', ['Uganda']],
        'UA' => ['UKR', ['Ukraine']],
        'AE' => ['ARE', ['United Arab Emirates', 'UAE']],
        'GB' => ['GBR', ['United Kingdom of Great Britain and Northern Ireland', 'United Kingdom', 'Great Britain', 'Britain', 'England', 'Scotland', 'Wales', 'Northern Ireland']],
        'US' => ['USA', ['United States of America', 'United States', 'America']],
        'UM' => ['UMI', ['United States Minor Outlying Islands']],
        'UY' => ['URY', ['Uruguay']],
        'UZ' => ['UZB', ['Uzbekistan']],
        'VU' => ['VUT', ['Vanuatu']],
        'VE' => ['VEN', ['Venezuela (Bolivarian Republic of)', 'Venezuela']],
        'VN' => ['VNM', ['Viet Nam', 'Vietnam']],
        'VG' => ['VGB', ['Virgin Islands (British)', 'British Virgin Islands']],
        'VI' => ['VIR', ['Virgin Islands (U.S.)', 'US Virgin Islands', 'United States Virgin Islands']],
        'WF' => ['WLF', ['Wallis and Futuna']],
        'EH' => ['ESH', ['Western Sahara']],
        'YE' => ['YEM', ['Yemen']],
        'ZM' => ['ZMB', ['Zambia']],
        'ZW' => ['ZWE', ['Zimbabwe']],
    ];

    /** @var array<string, string>|null normalized name => alpha-2 */
    private static ?array $nameIndex = null;

    /** @var array<string, string>|null alpha-3 => alpha-2 */
    private static ?array $alpha3Index = null;

    public function normalize(?string $value): ?string
    {
        $clean = $this->clean($value);
        if ($clean === null) {
            return null;
        }
        if (preg_match('/^[A-Za-z]{2}$/', $clean) === 1) {
            return $this->fromCode(strtoupper($clean));
        }
        $key = self::key($clean);

        return self::names()[$key] ?? self::alpha3()[strtoupper($key)] ?? null;
    }

    /**
     * Normalized names claimed by two different countries. Empty when the table is consistent.
     *
     * @return list<string>
     */
    public static function collisions(): array
    {
        $seen = [];
        $bad = [];
        foreach (self::COUNTRIES as $code => [$a3, $labels]) {
            foreach ($labels as $label) {
                $key = self::key($label);
                if (isset($seen[$key]) && $seen[$key] !== $code) {
                    $bad[] = $key;
                }
                $seen[$key] = $code;
            }
        }

        return $bad;
    }

    /** @return array<string, string> alpha-2 => official English name */
    public static function officialNames(): array
    {
        $out = [];
        foreach (self::COUNTRIES as $code => [$a3, $labels]) {
            $out[$code] = $labels[0];
        }

        return $out;
    }

    private function clean(?string $value): ?string
    {
        if ($value === null || strlen($value) > self::MAX_LENGTH * 4 || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $value));
        if ($clean === '' || mb_strlen($clean) > self::MAX_LENGTH) {
            return null;
        }

        return $clean;
    }

    private function fromCode(string $code): ?string
    {
        if (in_array($code, self::PSEUDO_CODES, true)) {
            return null;
        }
        $code = self::CODE_ALIASES[$code] ?? $code;

        return isset(self::COUNTRIES[$code]) ? $code : null;
    }

    private static function key(string $name): string
    {
        $key = strtr(mb_strtolower($name, 'UTF-8'), self::ACCENTS);
        $key = str_replace(['&', '.', "'", '’', '-', '_'], ['and', '', '', '', ' ', ' '], $key);
        $key = trim((string) preg_replace('/\s+/', ' ', $key));

        return str_starts_with($key, 'the ') ? substr($key, 4) : $key;
    }

    /** @return array<string, string> */
    private static function names(): array
    {
        if (self::$nameIndex === null) {
            self::$nameIndex = [];
            foreach (self::COUNTRIES as $code => [$a3, $labels]) {
                foreach ($labels as $label) {
                    self::$nameIndex[self::key($label)] = $code;
                }
            }
        }

        return self::$nameIndex;
    }

    /** @return array<string, string> */
    private static function alpha3(): array
    {
        if (self::$alpha3Index === null) {
            self::$alpha3Index = [];
            foreach (self::COUNTRIES as $code => [$a3]) {
                self::$alpha3Index[$a3] = $code;
            }
        }

        return self::$alpha3Index;
    }
}
