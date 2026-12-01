<?php

namespace App\Services\Providers;

use App\Exceptions\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ProviderHttpClient — central HTTP wrapper for all provider calls.
 *
 * FE-M06: Section 3 — API Resilience.
 *
 * Provides:
 *   - Configurable connection timeout (default 5s) and response timeout (default 30s)
 *   - Automatic retry with full-jitter exponential backoff for idempotent operations
 *   - 429 Retry-After header handling (rate-limit back-off)
 *   - Request/response logging via ProviderApiLogger (with sensitive field redaction)
 *   - Consistent error wrapping as ProviderException
 *
 * Usage:
 *   $client = new ProviderHttpClient($logger, $retryPolicy);
 *   $response = $client->get($providerIdentifier, $operation, $url, $headers, $query);
 *   $response = $client->post($providerIdentifier, $operation, $url, $headers, $body);
 *
 * Non-idempotent operations (createExecution, cancelExecution) are NEVER retried.
 * The RetryPolicy determines per-operation idempotency.
 */
class ProviderHttpClient
{
    public function __construct(
        private readonly ProviderApiLogger $logger,
        private readonly RetryPolicy       $retryPolicy,
    ) {}

    /**
     * Execute a GET request with retry logic for idempotent operations.
     *
     * @param  string  $providerIdentifier  For logging and error messages
     * @param  string  $operation           Operation name (see RetryPolicy)
     * @param  string  $url                 Full URL
     * @param  array   $headers             Request headers
     * @param  array   $query               Query parameters
     * @param  int|null $providerId         FK for logging; resolved by logger if null
     * @param  int|null $orderId            FK for logging
     * @throws ProviderException
     */
    public function get(
        string  $providerIdentifier,
        string  $operation,
        string  $url,
        array   $headers = [],
        array   $query = [],
        ?int    $providerId = null,
        ?int    $orderId = null,
    ): Response {
        $fullUrl = $this->buildUrl($url, $query);

        return $this->execute(
            providerIdentifier: $providerIdentifier,
            operation:          $operation,
            method:             'GET',
            url:                $fullUrl,
            headers:            $headers,
            body:               null,
            providerId:         $providerId,
            orderId:            $orderId,
            requestFn: function (PendingRequest $pending) use ($fullUrl, $headers) {
                return $pending->withHeaders($headers)->get($fullUrl);
            },
        );
    }

    /**
     * Execute a POST request. Non-idempotent operations are never retried.
     *
     * @param  string       $providerIdentifier
     * @param  string       $operation
     * @param  string       $url
     * @param  array        $headers
     * @param  array|string $body            Array is JSON-encoded; string is sent as-is.
     * @param  int|null     $providerId
     * @param  int|null     $orderId
     * @throws ProviderException
     */
    public function post(
        string       $providerIdentifier,
        string       $operation,
        string       $url,
        array        $headers = [],
        array|string $body = [],
        ?int         $providerId = null,
        ?int         $orderId = null,
    ): Response {
        $rawBody = is_array($body) ? json_encode($body) : $body;

        return $this->execute(
            providerIdentifier: $providerIdentifier,
            operation:          $operation,
            method:             'POST',
            url:                $url,
            headers:            $headers,
            body:               $rawBody,
            providerId:         $providerId,
            orderId:            $orderId,
            requestFn: function (PendingRequest $pending) use ($url, $headers, $rawBody) {
                return $pending
                    ->withHeaders($headers)
                    ->withBody($rawBody, 'application/json')
                    ->post($url);
            },
        );
    }

    // ── Core execution loop ───────────────────────────────────────────────────

    /**
     * Execute an HTTP request with retry logic, logging, and error handling.
     */
    private function execute(
        string   $providerIdentifier,
        string   $operation,
        string   $method,
        string   $url,
        array    $headers,
        ?string  $body,
        ?int     $providerId,
        ?int     $orderId,
        callable $requestFn,
    ): Response {
        $maxAttempts = $this->retryPolicy->maxAttempts($operation);
        $attempt     = 0;

        while (true) {
            $logId   = null;
            $start   = microtime(true);

            try {
                // Resolve provider ID for logging if not supplied
                $resolvedProviderId = $providerId ?? $this->logger->resolveProviderId($providerIdentifier);

                // Log the outbound request
                if ($resolvedProviderId !== null) {
                    $logId = $this->logger->logRequest(
                        providerId:  $resolvedProviderId,
                        operation:   $operation,
                        method:      $method,
                        url:         $url,
                        headers:     $headers,
                        body:        $body,
                        orderId:     $orderId,
                    );
                }

                $pending = $this->buildPendingRequest();
                /** @var Response $response */
                $response  = $requestFn($pending);
                $latencyMs = (int) ((microtime(true) - $start) * 1000);

                // Log the response
                if ($logId !== null) {
                    $this->logger->logResponse(
                        logId:           $logId,
                        httpStatus:      $response->status(),
                        latencyMs:       $latencyMs,
                        responseHeaders: $response->headers() ?? [],
                        responseBody:    $response->body(),
                    );
                }

                // Handle 429 — rate limit
                if ($response->status() === 429) {
                    if (! $this->retryPolicy->shouldRetryOn429($operation) || $attempt >= $maxAttempts - 1) {
                        return $response;
                    }

                    $retryAfter = $this->parseRetryAfter($response);
                    $backoffMs  = $this->retryPolicy->rateLimitBackoffSeconds($retryAfter) * 1000;

                    Log::warning("ProviderHttpClient: 429 from {$providerIdentifier}/{$operation}", [
                        'retry_after_seconds' => $retryAfter ?? 'not provided',
                        'waiting_ms'          => $backoffMs,
                        'attempt'             => $attempt + 1,
                        'max_attempts'        => $maxAttempts,
                    ]);

                    $this->sleep($backoffMs);
                    $attempt++;
                    continue;
                }

                return $response;

            } catch (ConnectionException $e) {
                $latencyMs = (int) ((microtime(true) - $start) * 1000);

                if ($logId !== null) {
                    $this->logger->logError($logId, $latencyMs, $e);
                }

                if ($attempt >= $maxAttempts - 1 || ! $this->retryPolicy->isIdempotent($operation)) {
                    throw new ProviderException(
                        "{$providerIdentifier}: connection error on {$operation} — {$e->getMessage()}",
                        $providerIdentifier,
                        null, 0, $e,
                    );
                }

                $backoffMs = $this->retryPolicy->backoffMs($attempt);
                $this->sleep($backoffMs);
                $attempt++;
                continue;
            }
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Build a PendingRequest pre-configured with our timeout settings.
     */
    private function buildPendingRequest(): PendingRequest
    {
        $connectTimeout  = (int) config('providers.http.connect_timeout_seconds', 5);
        $responseTimeout = (int) config('providers.http.response_timeout_seconds', 30);

        return Http::connectTimeout($connectTimeout)
                   ->timeout($responseTimeout);
    }

    /**
     * Build the full URL with query parameters appended.
     */
    private function buildUrl(string $base, array $query): string
    {
        if (empty($query)) {
            return $base;
        }

        $separator = str_contains($base, '?') ? '&' : '?';

        return $base . $separator . http_build_query($query);
    }

    /**
     * Parse the Retry-After header value as an integer number of seconds.
     * Returns null when the header is absent or non-numeric.
     */
    private function parseRetryAfter(Response $response): ?int
    {
        $value = $response->header('Retry-After');

        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        // Retry-After can also be an HTTP date — parse as timestamp delta
        $timestamp = strtotime($value);
        if ($timestamp !== false && $timestamp > time()) {
            return $timestamp - time();
        }

        return null;
    }

    /**
     * Sleep for a given number of milliseconds.
     * Uses usleep for precision; in tests this can be mocked.
     */
    private function sleep(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        usleep($milliseconds * 1000);
    }
}
