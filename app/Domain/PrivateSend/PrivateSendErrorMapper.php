<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Exceptions\PrivateSendException;
use App\Domain\PrivateSend\Exceptions\PrivateSendRequestException;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;

/** Turns a classified provider failure into a customer-safe error. The message never carries provider text. */
final class PrivateSendErrorMapper
{
    public static function forEstimate(ProviderCallException $e): PrivateSendException
    {
        return match ($e->kind) {
            ProviderErrorKind::AmountTooSmall => new PrivateSendRequestException('PRIVATE_SEND_AMOUNT_TOO_SMALL', 'The amount is below the minimum for this asset.'),
            ProviderErrorKind::AssetUnsupported => new PrivateSendRequestException('PRIVATE_SEND_ASSET_UNSUPPORTED', 'This asset is not available for private send.'),
            default => new PrivateSendRequestException('PRIVATE_SEND_PROVIDER_UNAVAILABLE', 'The provider is not available. Try again later.', 503),
        };
    }

    public static function providerUnavailable(): PrivateSendException
    {
        return new PrivateSendRequestException('PRIVATE_SEND_PROVIDER_UNAVAILABLE', 'The provider is not available. Try again later.', 503);
    }
}
