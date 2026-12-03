<?php

declare(strict_types=1);

namespace App\Http\Middleware\Investigation;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * FE-M11.1: audits EVERY request to /api/internal/investigation/v1/*.
 *
 * Registered as global middleware so it also sees unauthenticated requests, 404s, 405s,
 * throttled requests and requests rejected while fintech.investigation.enabled is false.
 * It records the service identity (user id, token id, token name), method, route, endpoint,
 * a SHA-256 of the canonical query parameters, response status, outcome, correlation id,
 * request id, source ip and duration in the append-only investigation_api_requests table.
 *
 * It never records the token, headers, request body, response body or raw query string.
 *
 * Fail closed: when the audit row cannot be written, the response is replaced by a 503 so
 * that no financial evidence is returned without an audit record.
 *
 * This is the only write the investigation API performs, and it targets only its own audit log.
 */
class AuditInvestigationRequest
{
    public const PATH_PATTERN = 'api/internal/investigation/v1/*';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is(self::PATH_PATTERN)) {
            return $next($request);
        }

        $started       = microtime(true);
        $correlationId = $this->correlationId($request);
        $request->attributes->set('investigation.correlation_id', $correlationId);

        $response = $next($request);

        try {
            $this->record($request, $response, $correlationId, $started);
        } catch (Throwable $e) {
            Log::error('Investigation API audit write failed; response withheld.', [
                'exception' => $e::class,
                'endpoint'  => $request->path(),
            ]);

            $response = response()->json([
                'code'           => 'AUDIT_UNAVAILABLE',
                'message'        => 'The request could not be audited and was not served.',
                'correlation_id' => $correlationId,
            ], 503);
        }

        $response->headers->set('X-Correlation-ID', $correlationId);

        return $response;
    }

    private function record(Request $request, Response $response, string $correlationId, float $started): void
    {
        $user   = $request->user();
        $token  = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $status = $response->getStatusCode();

        // Own (nested) transaction: a failed insert never poisons an outer transaction.
        DB::transaction(fn () => DB::table('investigation_api_requests')->insert([
            'service_user_id' => $user?->getAuthIdentifier(),
            'token_id'        => $token instanceof PersonalAccessToken ? $token->getKey() : null,
            'token_name'      => $token instanceof PersonalAccessToken ? Str::limit((string) $token->name, 120, '') : null,
            'http_method'     => Str::limit($request->method(), 10, ''),
            'route_name'      => $request->route()?->getName(),
            'endpoint'        => Str::limit('/' . $request->path(), 255, ''),
            'params_hash'     => self::paramsHash($request->query()),
            'response_status' => $status,
            'outcome'         => $this->outcome($status),
            'correlation_id'  => $correlationId,
            'request_id'      => $this->requestId($request),
            'source_ip'       => Str::limit((string) $request->ip(), 45, ''),
            'duration_ms'     => (int) round((microtime(true) - $started) * 1000),
            'created_at'      => now(),
        ]));
    }

    /** SHA-256 of the canonical (key-sorted, JSON) query parameters. */
    public static function paramsHash(array $query): string
    {
        $sorted = self::ksortRecursive($query);

        return hash('sha256', json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function ksortRecursive(array $value): array
    {
        ksort($value);

        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::ksortRecursive($v);
            }
        }

        return $value;
    }

    private function outcome(int $status): string
    {
        if ($status >= 200 && $status < 300) {
            return 'ok';
        }

        return match (true) {
            $status === 401 => 'unauthenticated',
            $status === 403 => 'forbidden',
            $status === 429 => 'throttled',
            $status === 503 && ! config('fintech.investigation.enabled', false) => 'disabled',
            $status >= 500 => 'server_error',
            default => 'client_error',
        };
    }

    private function correlationId(Request $request): string
    {
        $inbound = (string) $request->header('X-Correlation-ID', '');

        return preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $inbound) === 1 ? $inbound : (string) Str::uuid();
    }

    private function requestId(Request $request): ?string
    {
        $id = $request->attributes->get('request_id');

        return is_string($id) ? Str::limit($id, 64, '') : null;
    }
}
