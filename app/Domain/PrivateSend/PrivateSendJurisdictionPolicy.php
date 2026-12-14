<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Models\JurisdictionRule;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Strict jurisdiction policy for Private Send (proposal 6.2).
 *
 * The shared JurisdictionService falls back to wildcard rules (country + any product, any country + product,
 * any + any), so an allow-all row would silently allow Private Send. This policy reads jurisdiction_rules directly
 * and requires an explicit row for the exact country with product = 'private_send' and asset equal to the asset or '*'.
 * No row denies. Guests without a trusted country are denied regardless of exchange.guest_unknown_country_policy.
 *
 * The country of a user is the declared one (weak evidence); advisory until a geo provider exists.
 */
final class PrivateSendJurisdictionPolicy
{
    public const PRODUCT = 'private_send';

    public function forUser(User $user, string $assetCode): JurisdictionDecision
    {
        $country = $this->normalizeCountry($user->country);
        if ($country === null) {
            return JurisdictionDecision::deny('country_unknown');
        }

        return $this->decide($country, $assetCode, $user);
    }

    /**
     * Guest country comes only from the trusted CDN header (exchange.trust_country_header). Read-only config reuse.
     */
    public function forGuest(Request $request, string $assetCode): JurisdictionDecision
    {
        $country = null;
        if (config('exchange.trust_country_header') === true) {
            $raw = strtoupper(trim((string) $request->header((string) config('exchange.guest_country_header', 'CF-IPCountry'))));
            if (preg_match('/^[A-Z]{2}$/', $raw) === 1 && ! in_array($raw, ['XX', 'T1'], true)) {
                $country = $raw;
            }
        }
        if ($country === null) {
            return JurisdictionDecision::deny('country_unknown');
        }

        return $this->decide($country, $assetCode, null);
    }

    private function decide(string $country, string $assetCode, ?User $user): JurisdictionDecision
    {
        $rules = JurisdictionRule::query()->active()
            ->where('country_code', $country)
            ->where('product', self::PRODUCT)
            ->whereIn('asset_code', [strtoupper($assetCode), '*'])
            ->get();

        // Most specific wins: the exact asset row over the '*' row.
        $rule = $rules->firstWhere('asset_code', strtoupper($assetCode)) ?? $rules->firstWhere('asset_code', '*');
        if ($rule === null) {
            return JurisdictionDecision::deny('no_rule', $country);
        }

        $ref = 'jurisdiction_rules:'.$rule->id;
        if (! $rule->allowed) {
            return JurisdictionDecision::deny('rule_denies', $country, $ref);
        }
        if ($rule->manual_review_required) {
            // V1 has no review workflow for private transfers.
            return JurisdictionDecision::deny('manual_review_required', $country, $ref);
        }
        if ($rule->kyc_level_required > 0 && ($user === null || $user->kyc_status !== 'approved')) {
            return JurisdictionDecision::deny('kyc_required', $country, $ref);
        }

        return JurisdictionDecision::allow($country, $ref);
    }

    private function normalizeCountry(?string $country): ?string
    {
        $country = strtoupper(trim((string) $country));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
    }
}
