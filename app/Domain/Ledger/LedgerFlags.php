<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\LedgerDisabledException;
use RuntimeException;

/**
 * Feature flags for the double-entry ledger (INV-GATE-1). Everything defaults to OFF.
 */
final class LedgerFlags
{
    public static function enabled(): bool
    {
        return (bool) config('fintech.ledger.enabled', false);
    }

    /** @throws LedgerDisabledException */
    public static function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new LedgerDisabledException('The ledger is disabled (fintech.ledger.enabled is false).');
        }
    }

    /**
     * The ledger may become the authoritative balance source only after FE-M09a governance is
     * enforced and signed off. Neither governance key exists yet, so this always throws until
     * M09a defines them.
     */
    public static function assertAuthoritativeAllowed(): void
    {
        if (! config('fintech.governance.enforce', false) || ! config('fintech.governance.signed_off', false)) {
            throw new RuntimeException('Authoritative ledger mode needs FE-M09a governance enforced and signed off (INV-GATE-1).');
        }
    }

    public static function amountScale(): int
    {
        return max(0, (int) config('fintech.ledger.amount_scale', 8));
    }
}