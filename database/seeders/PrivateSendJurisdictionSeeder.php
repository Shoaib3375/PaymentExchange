<?php

namespace Database\Seeders;

use App\Domain\PrivateSend\CountryCodeNormalizer;
use App\Models\JurisdictionRule;
use Illuminate\Database\Seeder;
use ReflectionClassConstant;

/**
 * Private Send jurisdiction rows: one explicit row per ISO 3166-1 alpha-2 country (the strict policy has no
 * wildcard fallback, see PrivateSendJurisdictionPolicy).
 *
 * Operator decision: Private Send is open to every country except the jurisdictions the platform already blocks
 * for all products (JurisdictionSeeder: CU, IR, KP, SY, RU). Those get an explicit deny row. No KYC is required.
 *
 * Idempotent (updateOrCreate). Creating these rows does NOT enable Private Send: the master flag, the production
 * readiness checklist (live mode, real sanctions screening driver, compliance attestation, keys) still apply.
 * Review with counsel against current sanctions lists before go-live. To close a country, set allowed=false or
 * active=false on its row.
 *
 * Run: php artisan db:seed --class=PrivateSendJurisdictionSeeder --force
 */
class PrivateSendJurisdictionSeeder extends Seeder
{
    /** Same list as JurisdictionSeeder's restricted countries. */
    private const BLOCKED = ['CU', 'IR', 'KP', 'SY', 'RU'];

    public function run(): void
    {
        $countries = (new ReflectionClassConstant(CountryCodeNormalizer::class, 'COUNTRIES'))->getValue();

        foreach (array_keys($countries) as $code) {
            $blocked = in_array($code, self::BLOCKED, true);

            JurisdictionRule::updateOrCreate(
                [
                    'country_code'  => $code,
                    'customer_type' => '*',
                    'product'       => 'private_send',
                    'asset_code'    => '*',
                ],
                [
                    'allowed'                => ! $blocked,
                    'kyc_level_required'     => 0, // operator decision: Private Send needs no KYC (ChangeNOW private transfers are account-less)
                    'daily_limit'            => $blocked ? null : '5000.00',
                    'monthly_limit'          => $blocked ? null : '25000.00',
                    'per_transaction_limit'  => $blocked ? null : '5000.00',
                    'manual_review_required' => false,
                    'reason'                 => $blocked
                        ? 'Restricted jurisdiction (blocked for all products) — verify against current sanctions list.'
                        : 'Private Send allowed by operator decision — review with counsel before go-live.',
                    'active'                 => true,
                ]
            );
        }
    }
}
