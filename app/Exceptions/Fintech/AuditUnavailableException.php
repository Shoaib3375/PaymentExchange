<?php

declare(strict_types=1);

namespace App\Exceptions\Fintech;

use RuntimeException;
use Throwable;

/**
 * Phase 2B-3 (O6, fail-closed audit): a REQUIRED financial audit row could not be written while
 * fintech.audit.enabled is true. The financial operation must abort: the exception propagates, the
 * caller's transaction rolls back, and an HTTP caller receives 503 with code AUDIT_UNAVAILABLE.
 *
 * Deliberately NOT a DomainException / InvalidArgumentException so the existing 422 handlers of the
 * money controllers never swallow it. The original failure is kept as $previous for report().
 */
final class AuditUnavailableException extends RuntimeException
{
    public const CODE = 'AUDIT_UNAVAILABLE';

    public const MESSAGE = 'The financial audit trail is unavailable. The operation was not performed.';

    public function __construct(public readonly string $action = '', ?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
