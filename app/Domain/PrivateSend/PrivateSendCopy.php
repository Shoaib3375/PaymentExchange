<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

/**
 * Customer-facing copy owned by the backend. No claim of anonymity: the product reduces on-chain linkability only.
 */
final class PrivateSendCopy
{
    public const NOTICE = 'Private routing reduces on-chain linkability. It does not guarantee anonymity.';

    public const CREATE_UNKNOWN = 'We could not confirm the transfer. Do not send funds. Support will contact you.';

    public const PROVIDER_REVIEW = 'Provider verification is in progress. Contact support if this takes long.';
}
