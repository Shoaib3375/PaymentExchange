<?php

namespace App\Services\Providers;

/**
 * ProviderResponseRedactor — strips sensitive fields before writing to provider_responses.
 *
 * FE-M06: Section 2.2 — Sensitive Field Redaction Strategy.
 *
 * Rules:
 *   - API keys, tokens, secrets, private keys are NEVER stored in provider_responses.
 *   - Redaction happens at write time, not read time.
 *   - URL query parameters matching key/token/secret patterns are stripped.
 *   - Request headers with auth keys are replaced with '[REDACTED]'.
 *   - JSON request/response bodies have sensitive keys replaced recursively.
 *   - Error messages containing potential secrets (long hex strings) are stripped.
 *
 * This class does not inherit from FinancialAuditRedactionService (different context)
 * but imports the same sensitive key patterns as a reuse point.
 */
class ProviderResponseRedactor
{
    /**
     * Header names that should always be redacted.
     * Matched case-insensitively.
     */
    private const SENSITIVE_HEADERS = [
        'x-api-key',
        'x-api-signature',
        'x-api-sign',
        'x-changenow-api-key',
        'x-tatum-signature',
        'authorization',
        'x-auth-token',
        'x-secret',
        'x-private-key',
    ];

    /**
     * JSON body keys whose values should be replaced with '[REDACTED]'.
     * Matched case-insensitively against JSON object keys.
     */
    private const SENSITIVE_BODY_KEYS = [
        'api_key',
        'apikey',
        'apiKey',
        'secret',
        'private_key',
        'privateKey',
        'password',
        'token',
        'access_token',
        'accessToken',
        'x_api_signature',
        'signature',
        'auth',
    ];

    /**
     * URL query parameter names that should be stripped.
     * Matched case-insensitively.
     */
    private const SENSITIVE_URL_PARAMS = [
        'api_key',
        'apikey',
        'key',
        'token',
        'secret',
    ];

    /**
     * Redact sensitive information from a URL.
     *
     * Strips query parameters matching SENSITIVE_URL_PARAMS.
     * Example: https://api.simpleswap.io/v3/currencies?api_key=secret123
     *       → https://api.simpleswap.io/v3/currencies?api_key=[REDACTED]
     */
    public function redactUrl(string $url): string
    {
        $pattern = '/([?&])(' . implode('|', self::SENSITIVE_URL_PARAMS) . ')=([^&]*)/i';

        return preg_replace($pattern, '$1$2=[REDACTED]', $url) ?? $url;
    }

    /**
     * Redact sensitive headers from an associative array.
     *
     * Sensitive header values are replaced with '[REDACTED]'.
     * Header names themselves are preserved (they are not sensitive).
     *
     * @param  array<string, string|string[]>  $headers
     * @return array<string, string|string[]>
     */
    public function redactHeaders(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), self::SENSITIVE_HEADERS, true)) {
                $redacted[$name] = '[REDACTED]';
            } else {
                $redacted[$name] = $value;
            }
        }

        return $redacted;
    }

    /**
     * Redact sensitive fields from a JSON body string.
     *
     * Parses the JSON, applies recursive key-value redaction, and returns
     * the result as an array (to be stored as JSON in provider_responses).
     *
     * Returns null if the body is not valid JSON.
     *
     * @return array|null  Null for non-JSON bodies.
     */
    public function redactBody(?string $body): ?array
    {
        if ($body === null || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            // Non-JSON body — cannot safely redact; store a placeholder.
            return ['_redacted' => '[NON-JSON BODY REDACTED]'];
        }

        return $this->redactArray($decoded);
    }

    /**
     * Redact sensitive fields from an already-decoded array.
     *
     * @param  array  $data
     * @return array
     */
    public function redactArray(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if ($this->isSensitiveKey((string) $key)) {
                $result[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $result[$key] = $this->redactArray($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Redact potential secrets from an error message string.
     *
     * Replaces any run of 32+ hexadecimal characters (potential API key)
     * and common secret patterns with '[REDACTED]'.
     */
    public function redactErrorMessage(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        // Replace 32+ hex char runs (potential API keys or hashes)
        $message = preg_replace('/[0-9a-f]{32,}/i', '[REDACTED]', $message) ?? $message;

        // Replace base64-like strings that look like JWT or encoded secrets (40+ chars)
        $message = preg_replace('/[A-Za-z0-9+\/]{40,}={0,2}/', '[REDACTED]', $message) ?? $message;

        return $message;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Check whether a key name matches the sensitive keys list.
     * Case-insensitive comparison.
     */
    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);

        foreach (self::SENSITIVE_BODY_KEYS as $sensitive) {
            if (strtolower($sensitive) === $lower) {
                return true;
            }
        }

        return false;
    }
}
