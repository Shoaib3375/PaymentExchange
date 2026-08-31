<?php

namespace Database\Seeders;

use App\Models\JurisdictionRule;
use Illuminate\Database\Seeder;

/**
 * Seeds default jurisdiction rules.
 *
 * IMPORTANT: These are placeholder rules only.
 * The operator MUST review and adjust based on:
 *   - Legal opinion for each jurisdiction
 *   - Provider contract requirements
 *   - Applicable AML/KYC regulations
 *   - Sanctions lists (OFAC, EU, UN, etc.)
 *
 * See update/09_risk_compliance.md for the full requirements.
 */
class JurisdictionSeeder extends Seeder
{
    public function run(): void
    {
        $rules = [
            // Default: allow with KYC level 1 required
            [
                'country_code'         => '*',
                'customer_type'        => '*',
                'product'              => '*',
                'asset_code'           => '*',
                'allowed'              => true,
                'kyc_level_required'   => 1,
                'daily_limit'          => '5000.00',
                'monthly_limit'        => '25000.00',
                'per_transaction_limit'=> '5000.00',
                'manual_review_required' => false,
                'reason'               => 'Default allow rule — review for each jurisdiction before production.',
            ],

            // ── OFAC/UN sanctioned countries — block all ─────────────────────
            // These are example entries. Verify current sanctions lists before production.
            ...array_map(fn ($cc) => [
                'country_code'         => $cc,
                'customer_type'        => '*',
                'product'              => '*',
                'asset_code'           => '*',
                'allowed'              => false,
                'kyc_level_required'   => 0,
                'daily_limit'          => null,
                'monthly_limit'        => null,
                'per_transaction_limit'=> null,
                'manual_review_required' => false,
                'reason'               => 'Restricted jurisdiction — verify against current sanctions list.',
            ], ['CU', 'IR', 'KP', 'SY', 'RU']),
        ];

        foreach ($rules as $rule) {
            JurisdictionRule::updateOrCreate(
                [
                    'country_code'  => $rule['country_code'],
                    'customer_type' => $rule['customer_type'],
                    'product'       => $rule['product'],
                    'asset_code'    => $rule['asset_code'],
                ],
                $rule
            );
        }
    }
}
