<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Deprecation signalling, usage logging and the retirement switch for the LEGACY guest create
 * endpoint only (POST api/v1/guest/exchange). Applied to that single route.
 *
 * - Adds Deprecation, Sunset (only when configured) and Link rel="successor-version" headers.
 * - Writes a structured, PII-free log line and bumps a cache counter (removal evidence).
 * - When fintech.guest.legacy_exchange.enabled is false (or retire_after_sunset is true and the sunset date
 *   has passed), answers 410 Gone BEFORE validation, so no
 *   document is stored and no rows are created.
 *
 * It never changes validation or business behavior while the switch is on (default).
 * guest/orders is the canonical guest API and does not use this middleware.
 */
class DeprecateLegacyGuestExchange
{
    public const SUCCESSOR_PATH = '/api/v1/guest/orders';

    public const ERROR_CODE = 'GUEST_LEGACY_EXCHANGE_RETIRED';

    public const COUNTER_KEY = 'metrics:guest_legacy_exchange:create_total';

    public function handle(Request $request, Closure $next): Response
    {
        $enabled = (bool) config('fintech.guest.legacy_exchange.enabled', true) && ! $this->retiredBySunset();

        $response = $enabled
            ? $next($request)
            : new JsonResponse([
                'message' => 'This endpoint has been retired. Use POST '.self::SUCCESSOR_PATH.' (no account, KYC or document upload required).',
                'code' => self::ERROR_CODE,
                'successor' => self::SUCCESSOR_PATH,
            ], 410);

        $this->addHeaders($response);
        $this->recordUsage($request, $response, $enabled);

        return $response;
    }

    /**
     * Optional automatic retirement (default off): true only when the flag is on AND a parsable sunset date has passed.
     * An unset or unparsable date never retires the endpoint.
     */
    private function retiredBySunset(): bool
    {
        if (! (bool) config('fintech.guest.legacy_exchange.retire_after_sunset', false)) {
            return false;
        }
        $sunset = config('fintech.guest.legacy_exchange.sunset_at');
        if (! is_string($sunset) || trim($sunset) === '') {
            return false;
        }
        try {
            return Carbon::now()->greaterThanOrEqualTo(Carbon::parse($sunset));
        } catch (Throwable) {
            return false;
        }
    }

    private function addHeaders(Response $response): void
    {
        // Simple form. RFC 9745 defines the date form (Deprecation: @<unix-seconds>); the owner
        // can switch to it once a deprecation date is chosen.
        $response->headers->set('Deprecation', 'true');
        $response->headers->set('Link', '<'.self::SUCCESSOR_PATH.'>; rel="successor-version"', false);

        $sunset = config('fintech.guest.legacy_exchange.sunset_at');
        if (is_string($sunset) && trim($sunset) !== '') {
            try {
                $response->headers->set('Sunset', Carbon::parse($sunset)->utc()->toRfc7231String());
            } catch (Throwable) {
                // An unparsable value must never break the endpoint; the header is simply omitted.
            }
        }
    }

    private function recordUsage(Request $request, Response $response, bool $enabled): void
    {
        try {
            Log::info('guest.legacy_exchange.create', [
                'route' => 'POST /api/v1/guest/exchange',
                'status' => $response->getStatusCode(),
                'switch_enabled' => $enabled,
                'client_family' => $this->clientFamily((string) $request->userAgent()),
                'origin_host' => $this->originHost($request),
                'request_id' => $request->attributes->get('request_id'),
            ]);

            Cache::add(self::COUNTER_KEY, 0);
            Cache::increment(self::COUNTER_KEY);
        } catch (Throwable) {
            // Observability must never affect the response.
        }
    }

    /** Coarse client family only; the raw User-Agent is never logged. */
    private function clientFamily(string $ua): string
    {
        $ua = strtolower($ua);

        return match (true) {
            $ua === '' => 'none',
            str_contains($ua, 'k6') => 'k6',
            str_contains($ua, 'curl') => 'curl',
            str_contains($ua, 'python') => 'python',
            str_contains($ua, 'postman') => 'postman',
            str_contains($ua, 'node') || str_contains($ua, 'axios') => 'node',
            str_contains($ua, 'mozilla') => 'browser',
            default => 'other',
        };
    }

    /** Host of the Origin header (no path, query or credentials), or null. */
    private function originHost(Request $request): ?string
    {
        $origin = (string) $request->headers->get('Origin', '');
        $host = $origin !== '' ? parse_url($origin, PHP_URL_HOST) : null;

        return is_string($host) ? substr($host, 0, 100) : null;
    }
}
