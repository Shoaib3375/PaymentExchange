<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

/**
 * Reads the monitoring jurisdiction policy from fintech.monitoring.jurisdiction.policy.
 * EMPTY by default (needs legal/compliance review). It is separate from the enforcing
 * jurisdiction_rules table and the CheckJurisdiction middleware, which are untouched.
 * 'deny' means "flag for review". This class never enforces anything.
 */
final class JurisdictionPolicy
{
    public const ALLOW = 'allow';

    public const REVIEW = 'review';

    public const DENY = 'deny';

    public const UNKNOWN = 'unknown';

    /** @return array<string, string> */
    public function entries(): array
    {
        $policy = config('fintech.monitoring.jurisdiction.policy', []);
        if (! is_array($policy)) {
            return [];
        }
        $out = [];
        foreach ($policy as $country => $action) {
            if (is_string($country) && is_string($action) && in_array($action, [self::ALLOW, self::REVIEW, self::DENY], true)) {
                $out[strtoupper($country)] = $action;
            }
        }

        return $out;
    }

    public function isEmpty(): bool
    {
        return $this->entries() === [];
    }

    public function decide(?string $countryCode): string
    {
        $code = strtoupper(trim((string) $countryCode));
        if ($code === '') {
            return self::UNKNOWN;
        }

        return $this->entries()[$code] ?? self::UNKNOWN;
    }
}
