<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Enums;

/**
 * Classification of a provider answer. decide on HTTP status first, then body (contract section 8).
 */
enum ProviderErrorKind: string
{
    case Ok = 'ok';
    case AmountTooSmall = 'amount_too_small';
    case AssetUnsupported = 'asset_unsupported';
    case RecipientInvalid = 'recipient_invalid';
    case RateExpired = 'rate_expired';
    case BadParams = 'bad_params';
    case NotFound = 'not_found';
    case BadId = 'bad_id';
    case Auth = 'auth';
    case Forbidden = 'forbidden';
    case PathError = 'path_error';
    case RateLimited = 'rate_limited';
    case Server = 'server';
    case Timeout = 'timeout';
    case Malformed = 'malformed';

    /**
     * True only when the answer proves no transfer exists (proposal 3.4). Everything else leaves a create ambiguous.
     */
    public function provesCreateNotCreated(): bool
    {
        return in_array($this, [
            self::AmountTooSmall, self::AssetUnsupported, self::RecipientInvalid, self::RateExpired,
            self::BadParams, self::Auth, self::Forbidden, self::RateLimited,
        ], true);
    }

    /** Failures that count towards the circuit breaker. */
    public function countsAsProviderFailure(): bool
    {
        return in_array($this, [self::Server, self::Timeout, self::Auth, self::PathError, self::Forbidden], true);
    }
}
