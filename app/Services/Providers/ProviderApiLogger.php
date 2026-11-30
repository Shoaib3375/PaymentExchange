<?php

namespace App\Services\Providers;

use App\Models\LiquidityProvider;
use App\Models\ProviderApiLog;
use Illuminate\Support\Facades\Log;

/**
 * ProviderApiLogger — logs provider HTTP calls to provider_responses.
 *
 * FE-M06: Section 2 — Provider API Logs.
 *
 * Usage pattern:
 *   $logId = $logger->logRequest($providerId, $operation, $method, $url, $headers, $body);
 *   // ... make HTTP call ...
 *   $logger->logResponse($logId, $httpStatus, $latencyMs, $responseHeaders, $responseBody);
 *   // or on error:
 *   $logger->logError($logId, $latencyMs, $exception);
 *
 * All sensitive fields are redacted before writing via ProviderResponseRedactor.
 * Never logs full auth headers.
 */
class ProviderApiLogger
{
    public function __construct(
        private readonly ProviderResponseRedactor $redactor,
    ) {}

    /**
     * Log an outbound request (before the HTTP call).
     *
     * @param  int          $providerId          FK to liquidity_providers.id
     * @param  string       $operation           e.g. 'createExecution', 'getStatus'
     * @param  string       $method              HTTP method (GET, POST, etc.)
     * @param  string       $url                 Full URL (will be redacted)
     * @param  array        $headers             Request headers (will be redacted)
     * @param  string|null  $body                Raw request body (will be redacted)
     * @param  int|null     $orderId
     * @param  int|null     $providerExecutionId
     * @return int|null                          The new log row ID (use in logResponse/logError)
     */
    public function logRequest(
        int     $providerId,
        string  $operation,
        string  $method,
        string  $url,
        array   $headers = [],
        ?string $body = null,
        ?int    $orderId = null,
        ?int    $providerExecutionId = null,
    ): ?int {
        try {
            $log = ProviderApiLog::create([
                'provider_id'              => $providerId,
                'provider_execution_id'    => $providerExecutionId,
                'order_id'                 => $orderId,
                'direction'                => 'outbound',
                'http_method'              => strtoupper($method),
                'endpoint_url'             => $this->redactor->redactUrl($url),
                'operation'                => $operation,
                'request_headers_redacted' => $this->redactor->redactHeaders($headers),
                'request_body_redacted'    => $this->redactor->redactBody($body),
                'is_error'                 => false,
            ]);

            return $log->id;
        } catch (\Throwable $e) {
            // Logger must never throw — log to application log and continue.
            Log::error('ProviderApiLogger: failed to write request log', [
                'provider_id' => $providerId,
                'operation'   => $operation,
                'error'       => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Write a second 'response' row for an outbound call.
     *
     * The provider_responses table is append-only (enforced by a PG trigger).
     * Instead of updating the original 'outbound' request row, we insert a
     * companion row with direction='response' that carries the response details.
     * Both rows share the same request_log_id FK so they can be joined.
     *
     * @param  int|null     $logId               Row ID returned by logRequest()
     * @param  int          $httpStatus           HTTP response status code
     * @param  int          $latencyMs            Round-trip latency in milliseconds
     * @param  array        $responseHeaders      Response headers (will be redacted)
     * @param  string|null  $responseBody         Raw response body (will be redacted)
     */
    public function logResponse(
        ?int    $logId,
        int     $httpStatus,
        int     $latencyMs,
        array   $responseHeaders = [],
        ?string $responseBody = null,
    ): void {
        if ($logId === null) {
            return;
        }

        try {
            // Fetch the original request row so we can copy context columns.
            $requestRow = ProviderApiLog::find($logId);
            if (! $requestRow) {
                return;
            }

            ProviderApiLog::create([
                'provider_id'               => $requestRow->provider_id,
                'provider_execution_id'     => $requestRow->provider_execution_id,
                'order_id'                  => $requestRow->order_id,
                'direction'                 => 'response',
                'http_method'               => $requestRow->http_method,
                'endpoint_url'              => $requestRow->endpoint_url,
                'operation'                 => $requestRow->operation,
                'http_status'               => $httpStatus,
                'latency_ms'                => $latencyMs,
                'response_headers_redacted' => $this->redactor->redactHeaders($responseHeaders),
                'response_body_redacted'    => $this->redactor->redactArray(
                    (array) json_decode($responseBody ?? '{}', true)
                ),
                'is_error'                  => $httpStatus >= 400,
            ]);
        } catch (\Throwable $e) {
            Log::error('ProviderApiLogger: failed to write response log', [
                'log_id'  => $logId,
                'status'  => $httpStatus,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Write a 'response' row recording an exception from an outbound call.
     */
    public function logError(
        ?int        $logId,
        int         $latencyMs,
        \Throwable  $exception,
    ): void {
        if ($logId === null) {
            return;
        }

        try {
            $requestRow = ProviderApiLog::find($logId);
            if (! $requestRow) {
                return;
            }

            ProviderApiLog::create([
                'provider_id'            => $requestRow->provider_id,
                'provider_execution_id'  => $requestRow->provider_execution_id,
                'order_id'               => $requestRow->order_id,
                'direction'              => 'response',
                'http_method'            => $requestRow->http_method,
                'endpoint_url'           => $requestRow->endpoint_url,
                'operation'              => $requestRow->operation,
                'latency_ms'             => $latencyMs,
                'is_error'               => true,
                'error_class'            => get_class($exception),
                'error_message_redacted' => $this->redactor->redactErrorMessage($exception->getMessage()),
            ]);
        } catch (\Throwable $e) {
            Log::error('ProviderApiLogger: failed to write error log', [
                'log_id' => $logId,
                'error'  => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log an inbound webhook delivery.
     *
     * @param  int          $providerId
     * @param  string       $operation   e.g. 'webhook_received'
     * @param  array        $headers     Request headers (will be redacted)
     * @param  string|null  $rawBody
     * @param  int          $httpStatus  Status code returned to the provider
     * @param  int|null     $orderId
     * @return int|null
     */
    public function logInbound(
        int     $providerId,
        string  $operation,
        array   $headers = [],
        ?string $rawBody = null,
        int     $httpStatus = 200,
        ?int    $orderId = null,
    ): ?int {
        try {
            $log = ProviderApiLog::create([
                'provider_id'              => $providerId,
                'order_id'                 => $orderId,
                'direction'                => 'inbound',
                'operation'                => $operation,
                'http_status'              => $httpStatus,
                'request_headers_redacted' => $this->redactor->redactHeaders($headers),
                'request_body_redacted'    => $this->redactor->redactBody($rawBody),
                'is_error'                 => $httpStatus >= 400,
            ]);

            return $log->id;
        } catch (\Throwable $e) {
            Log::error('ProviderApiLogger: failed to write inbound log', [
                'provider_id' => $providerId,
                'operation'   => $operation,
                'error'       => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Resolve a provider's DB id from its identifier string.
     * Returns null when not found (non-fatal — logging proceeds without FK).
     */
    public function resolveProviderId(string $identifier): ?int
    {
        return LiquidityProvider::where('identifier', $identifier)->value('id');
    }
}
