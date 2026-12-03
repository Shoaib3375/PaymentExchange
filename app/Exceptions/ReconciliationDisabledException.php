<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * FE-M08 — Thrown when a reconciliation entry point is called but
 * config('fintech.reconciliation.enabled') is false.
 *
 * Every ReconciliationService public method and every Artisan command
 * throws / checks this guard before doing any work.
 */
class ReconciliationDisabledException extends RuntimeException
{
    public function __construct(string $message = '')
    {
        parent::__construct(
            $message ?: 'Financial reconciliation is disabled. Set FINTECH_RECONCILIATION_ENABLED=true to enable.'
        );
    }
}
