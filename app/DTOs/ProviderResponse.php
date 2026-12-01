<?php

namespace App\DTOs;

/**
 * ProviderResponse — typed result DTO returned by all provider adapter operations.
 *
 * FE-M06: Section 1.2 — typed DTO so the reconciliation job and execution guard
 * can branch on the result without silent null-falls.
 *
 * Fields
 *   success        — whether the operation succeeded at the HTTP/API level
 *   data           — normalised response data (operation-specific)
 *   rawResponse    — full provider response body, redacted (see ProviderResponseRedactor)
 *   httpStatus     — HTTP status code (0 when no HTTP call was made)
 *   provider       — provider identifier string (matches liquidity_providers.identifier)
 *   operation      — operation name: 'createQuote', 'getQuote', 'createTransaction',
 *                    'getTransaction', 'verifyTransaction', 'getSettlementStatus',
 *                    'requestCancellation', 'findByClientReference'
 *   idempotencyKey — client-side idempotency UUID for create operations; null for reads
 *   durationMs     — round-trip latency in milliseconds
 */
final readonly class ProviderResponse
{
    public function __construct(
        public bool    $success,
        public array   $data,
        public array   $rawResponse,
        public int     $httpStatus,
        public string  $provider,
        public string  $operation,
        public ?string $idempotencyKey,
        public int     $durationMs,
    ) {}

    /**
     * Quick factory for a successful response.
     */
    public static function success(
        string  $provider,
        string  $operation,
        array   $data,
        array   $rawResponse = [],
        int     $httpStatus = 200,
        ?string $idempotencyKey = null,
        int     $durationMs = 0,
    ): self {
        return new self(
            success:        true,
            data:           $data,
            rawResponse:    $rawResponse,
            httpStatus:     $httpStatus,
            provider:       $provider,
            operation:      $operation,
            idempotencyKey: $idempotencyKey,
            durationMs:     $durationMs,
        );
    }

    /**
     * Quick factory for a failed response.
     */
    public static function failure(
        string  $provider,
        string  $operation,
        array   $data = [],
        array   $rawResponse = [],
        int     $httpStatus = 0,
        ?string $idempotencyKey = null,
        int     $durationMs = 0,
    ): self {
        return new self(
            success:        false,
            data:           $data,
            rawResponse:    $rawResponse,
            httpStatus:     $httpStatus,
            provider:       $provider,
            operation:      $operation,
            idempotencyKey: $idempotencyKey,
            durationMs:     $durationMs,
        );
    }

    /**
     * Factory for "not supported" responses — used by optional adapter methods
     * that the provider does not implement.
     */
    public static function notSupported(string $provider, string $operation): self
    {
        return new self(
            success:        false,
            data:           ['reason' => 'not_supported'],
            rawResponse:    [],
            httpStatus:     0,
            provider:       $provider,
            operation:      $operation,
            idempotencyKey: null,
            durationMs:     0,
        );
    }

    public function wasFound(): bool
    {
        return $this->success && ($this->data['status'] ?? '') === 'found';
    }

    public function isAuthoritativelyAbsent(): bool
    {
        return ! $this->success && ($this->data['status'] ?? '') === 'not_found';
    }

    public function isNotSupported(): bool
    {
        return ($this->data['reason'] ?? '') === 'not_supported';
    }
}
