<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use Illuminate\Support\Str;

/**
 * Phase 2B-3: correlation id for financial audit rows that have no operation-specific id.
 *
 * Order: X-Correlation-ID header, the request id assigned by the RequestId middleware, the raw
 * X-Request-ID header, else ONE UUID generated per request / command process and reused for every
 * audit row of that request. Never carries PII.
 */
final class AuditContext
{
    private const CONTAINER_KEY = 'fintech.audit.correlation_id';

    /** request_id column is varchar(64) as well. */
    public static function requestId(): ?string
    {
        $request = app()->bound('request') ? request() : null;
        $id = $request?->attributes->get('request_id') ?? $request?->header('X-Request-ID');

        return is_string($id) && $id !== '' && strlen($id) <= 64 ? $id : null;
    }

    public static function correlationId(): string
    {
        $request = app()->bound('request') ? request() : null;

        if ($request !== null) {
            foreach ([$request->header('X-Correlation-ID'), $request->attributes->get('request_id'), $request->header('X-Request-ID')] as $candidate) {
                // financial_audit_entries.correlation_id is varchar(64): a longer client value is ignored.
                if (is_string($candidate) && $candidate !== '' && strlen($candidate) <= 64) {
                    return $candidate;
                }
            }
        }

        if (! app()->bound(self::CONTAINER_KEY)) {
            app()->instance(self::CONTAINER_KEY, (string) Str::uuid());
        }

        return (string) app(self::CONTAINER_KEY);
    }
}
