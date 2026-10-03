<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns a unique request ID to every inbound request and propagates it
 * across logs, response headers, and Sentry context.
 *
 * Priority:
 *   1. Use the client-supplied X-Request-ID header if it is a valid UUID v4
 *      (e.g. from the Next.js frontend or a trusted upstream proxy).
 *   2. Otherwise generate a new `req_` prefixed ULID — more readable in logs.
 *
 * The ID is:
 *   - Added to Laravel's log context (appears on every subsequent log line).
 *   - Set as a Sentry tag when sentry-laravel is installed.
 *   - Returned in the X-Request-ID response header.
 */
class RequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $inbound = $request->header('X-Request-ID', '');

        // Accept client-supplied ID only if it looks like a valid UUID v4
        // (prevents log injection via a crafted header value)
        $requestId = $this->isValidUuid((string) $inbound)
            ? (string) $inbound
            : 'req_' . Str::ulid();

        // Store on the request so controllers can access it
        $request->attributes->set('request_id', $requestId);

        // Inject into all subsequent log records for this request
        Log::withContext(['request_id' => $requestId]);

        // Tag Sentry transaction if SDK is present
        if (class_exists(\Sentry\SentrySdk::class)) {
            \Sentry\configureScope(function (\Sentry\State\Scope $scope) use ($requestId): void {
                $scope->setTag('request_id', $requestId);
            });
        }

        $response = $next($request);

        // Echo it back so the frontend can correlate request → response
        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }

    private function isValidUuid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value
        );
    }
}
