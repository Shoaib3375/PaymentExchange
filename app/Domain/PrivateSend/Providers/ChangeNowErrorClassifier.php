<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;

/**
 * HTTP answer to ProviderErrorKind (proposal 3.4, contract section 8). Decides on the HTTP status first and the body
 * second. The body may be text/plain (401, 404, 405) and `error` may be a string or a number. It never returns or
 * stores the body: provider messages echo addresses.
 */
final class ChangeNowErrorClassifier
{
    /**
     * @return array{kind: ProviderErrorKind, retryAfter: int|null}
     */
    public function classify(int $httpStatus, string $body, ?string $retryAfterHeader = null): array
    {
        $kind = match (true) {
            $httpStatus >= 200 && $httpStatus < 300 => $this->isJsonObject($body) ? ProviderErrorKind::Ok : ProviderErrorKind::Malformed,
            $httpStatus === 400 => $this->classifyBadRequest($body),
            $httpStatus === 401 => ProviderErrorKind::Auth,
            $httpStatus === 403 => ProviderErrorKind::Forbidden,
            $httpStatus === 404, $httpStatus === 405 => ProviderErrorKind::PathError,
            $httpStatus === 429 => ProviderErrorKind::RateLimited,
            $httpStatus >= 500 => ProviderErrorKind::Server,
            default => ProviderErrorKind::Malformed,
        };

        return [
            'kind' => $kind,
            'retryAfter' => $kind === ProviderErrorKind::RateLimited ? $this->retryAfter($retryAfterHeader) : null,
        ];
    }

    private function classifyBadRequest(string $body): ProviderErrorKind
    {
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return ProviderErrorKind::BadParams;
        }

        $error = $json['error'] ?? null;
        $message = is_string($json['message'] ?? null) ? strtolower($json['message']) : '';

        if ($error === 404 || $error === '404' || str_starts_with($message, 'request failed with status 404')) {
            return ProviderErrorKind::NotFound;
        }
        if ($error === 'not_valid_params' || str_contains($message, 'not valid id')) {
            return ProviderErrorKind::BadId;
        }
        if (is_string($error) && str_contains(strtolower($error), 'rate_id')) {
            return ProviderErrorKind::RateExpired;
        }
        if (str_contains($message, 'too small')) {
            return ProviderErrorKind::AmountTooSmall;
        }
        if (str_contains($message, 'is not supported')) {
            return ProviderErrorKind::AssetUnsupported;
        }
        if (preg_match('/is not valid .*address/', $message) === 1) {
            return ProviderErrorKind::RecipientInvalid;
        }
        if (str_contains($message, 'rate') && (str_contains($message, 'expired') || str_contains($message, 'not found'))) {
            return ProviderErrorKind::RateExpired;
        }

        return ProviderErrorKind::BadParams;
    }

    private function isJsonObject(string $body): bool
    {
        return is_array(json_decode($body, true));
    }

    /** Seconds from a numeric Retry-After. HTTP-date values are not trusted (format unverified): null. */
    private function retryAfter(?string $header): ?int
    {
        if ($header === null || preg_match('/\A\d{1,5}\z/', trim($header)) !== 1) {
            return null;
        }

        return (int) trim($header);
    }
}
