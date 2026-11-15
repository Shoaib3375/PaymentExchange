<?php

namespace App\Services;

use App\Models\JurisdictionRule;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * JurisdictionService — evaluates whether a customer/transaction is permitted.
 *
 * Rules (09_risk_compliance.md):
 *   - Never hard-code jurisdiction rules in application logic.
 *   - Rules are stored in jurisdiction_rules and cached for performance.
 *   - Most-specific rule wins: country+product+asset > country+product > country > '*'.
 *   - IP blocking is handled separately in CheckJurisdiction middleware.
 *
 * Result shape:
 *   allowed             bool
 *   kyc_level_required  int
 *   daily_limit         string|null
 *   monthly_limit       string|null
 *   per_transaction_limit string|null
 *   manual_review_required bool
 *   reason              string|null
 */
class JurisdictionService
{
    private const CACHE_TTL = 300; // 5 minutes

    /**
     * Check whether a customer is allowed to perform a given product/asset action.
     *
     * @return array{allowed: bool, kyc_level_required: int, daily_limit: ?string,
     *               monthly_limit: ?string, per_transaction_limit: ?string,
     *               manual_review_required: bool, reason: ?string}
     */
    public function check(
        User $user,
        string $product = 'exchange',
        string $assetCode = '*',
        ?string $overrideCountry = null,
    ): array {
        $country = strtoupper($overrideCountry ?? $user->country ?? '');

        if (empty($country)) {
            return $this->deny('Customer country is not set.');
        }

        return $this->checkCountry($country, $product, $assetCode);
    }

    /**
     * Rule lookup for a bare country code (no User). Used for guests whose
     * country comes from a trusted request header. Same result shape as check().
     *
     * @return array{allowed: bool, kyc_level_required: int, daily_limit: ?string,
     *               monthly_limit: ?string, per_transaction_limit: ?string,
     *               manual_review_required: bool, reason: ?string}
     */
    public function checkCountry(string $country, string $product = 'exchange', string $assetCode = '*'): array
    {
        $country = strtoupper($country);

        // Try most-specific to least-specific rule
        $rule = $this->findRule($country, $product, $assetCode)
            ?? $this->findRule($country, $product, '*')
            ?? $this->findRule($country, '*', '*')
            ?? $this->findRule('*', $product, $assetCode)
            ?? $this->findRule('*', '*', '*');

        if (! $rule) {
            // No rule means default-deny
            return $this->deny("No jurisdiction rule configured for country '{$country}'.");
        }

        if (! $rule->allowed) {
            return $this->deny($rule->reason ?? "Transactions are not permitted from '{$country}'.");
        }

        return [
            'allowed'                => true,
            'kyc_level_required'     => $rule->kyc_level_required,
            'daily_limit'            => $rule->daily_limit ? (string) $rule->daily_limit : null,
            'monthly_limit'          => $rule->monthly_limit ? (string) $rule->monthly_limit : null,
            'per_transaction_limit'  => $rule->per_transaction_limit ? (string) $rule->per_transaction_limit : null,
            'manual_review_required' => $rule->manual_review_required,
            'reason'                 => null,
        ];
    }

    /**
     * Quick check — returns true when the country is allowed for any transaction.
     */
    public function isCountryAllowed(string $countryCode, string $product = 'exchange'): bool
    {
        return $this->check(new User(['country' => $countryCode]), $product)['allowed'];
    }

    /**
     * Assert user meets the KYC level required by jurisdiction.
     *
     * @throws \InvalidArgumentException when KYC level insufficient.
     */
    public function assertKycLevel(User $user, int $requiredLevel): void
    {
        $userLevel = $this->resolveUserKycLevel($user);

        if ($userLevel < $requiredLevel) {
            throw new \InvalidArgumentException(
                "KYC level {$requiredLevel} required. Your current level is {$userLevel}. " .
                "Please complete identity verification."
            );
        }
    }

    /**
     * Assert the transaction amount does not exceed per-transaction limit.
     *
     * @throws \InvalidArgumentException when limit exceeded.
     */
    public function assertTransactionLimit(User $user, string $amount, string $product = 'exchange', string $assetCode = '*'): void
    {
        $rule = $this->check($user, $product, $assetCode);

        if (! $rule['allowed']) {
            throw new \InvalidArgumentException($rule['reason'] ?? 'Transaction not permitted.');
        }

        if ($rule['per_transaction_limit'] !== null) {
            if (bccomp($amount, $rule['per_transaction_limit'], 8) > 0) {
                throw new \InvalidArgumentException(
                    "Amount exceeds the per-transaction limit of {$rule['per_transaction_limit']}."
                );
            }
        }
    }

    // ── Rule seeding helpers ──────────────────────────────────────────────────

    /**
     * Upsert a jurisdiction rule. Used by admin + seeder.
     */
    public function upsertRule(array $data): JurisdictionRule
    {
        $rule = JurisdictionRule::updateOrCreate(
            [
                'country_code'  => strtoupper($data['country_code']),
                'customer_type' => $data['customer_type'] ?? '*',
                'product'       => $data['product'] ?? '*',
                'asset_code'    => strtoupper($data['asset_code'] ?? '*'),
            ],
            array_merge($data, ['active' => $data['active'] ?? true])
        );

        $this->flushCache();

        return $rule;
    }

    public function flushCache(): void
    {
        Cache::forget('jurisdiction_rules_all');
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function findRule(string $country, string $product, string $asset): mixed
    {
        return $this->allRules()
            ->first(fn ($r) =>
                $r->country_code  === $country
                && $r->product    === $product
                && $r->asset_code === strtoupper($asset)
            );
    }

    /**
     * Load all active rules.
     *
     * We deliberately do NOT cache Eloquent Collection objects — they
     * cannot be safely serialized by the database/array cache drivers.
     * Instead we cache a plain PHP array and re-hydrate on each hit.
     */
    private function allRules(): \Illuminate\Support\Collection
    {
        $rows = Cache::remember('jurisdiction_rules_all', self::CACHE_TTL, function () {
            return JurisdictionRule::where('active', true)
                ->get()
                ->map(fn ($r) => [
                    'country_code'          => $r->country_code,
                    'customer_type'         => $r->customer_type,
                    'product'               => $r->product,
                    'asset_code'            => $r->asset_code,
                    'allowed'               => (bool) $r->allowed,
                    'kyc_level_required'    => (int)  $r->kyc_level_required,
                    'daily_limit'           => $r->daily_limit    ? (string) $r->daily_limit    : null,
                    'monthly_limit'         => $r->monthly_limit  ? (string) $r->monthly_limit  : null,
                    'per_transaction_limit' => $r->per_transaction_limit ? (string) $r->per_transaction_limit : null,
                    'manual_review_required'=> (bool) $r->manual_review_required,
                    'reason'                => $r->reason,
                ])
                ->all(); // store as plain PHP array, not Eloquent Collection
        });

        // Re-wrap the plain array as a Collection for fluent filtering
        return collect(is_array($rows) ? $rows : [])
            ->map(fn ($r) => (object) $r);
    }

    private function deny(string $reason): array
    {
        return [
            'allowed'                => false,
            'kyc_level_required'     => 0,
            'daily_limit'            => null,
            'monthly_limit'          => null,
            'per_transaction_limit'  => null,
            'manual_review_required' => false,
            'reason'                 => $reason,
        ];
    }

    private function resolveUserKycLevel(User $user): int
    {
        return match ($user->kyc_status) {
            'approved' => 1,
            default    => 0,
        };
    }
}
