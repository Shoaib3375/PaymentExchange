<?php

declare(strict_types=1);

namespace App\Exceptions\Fintech;

use RuntimeException;

/**
 * Phase 2B-3 (AUDIT_REQUIRED gate): a hold or governance path was called while an activation flag
 * (fintech.wallet.withdrawal_holds.enabled, fintech.wallet.holds_enabled or fintech.governance.enforce)
 * is on but fintech.audit.enabled is off, and fintech.audit.required_for_activation is true.
 * Thrown before any write. HTTP callers receive 503 with code AUDIT_REQUIRED.
 */
final class AuditRequiredException extends RuntimeException
{
    public const CODE = 'AUDIT_REQUIRED';

    public const MESSAGE = 'Financial audit must be enabled (fintech.audit.enabled) while wallet holds or governance enforcement are on. The operation was not performed.';

    public function __construct(public readonly string $path = '')
    {
        parent::__construct(self::MESSAGE);
    }
}
