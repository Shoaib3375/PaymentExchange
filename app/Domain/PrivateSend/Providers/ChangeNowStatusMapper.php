<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\Money\DecimalString;
use App\Domain\PrivateSend\Dto\StatusSnapshot;
use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;

/**
 * The ONLY place that knows ChangeNOW status strings and by-id field names.
 *
 * Every mapping below is ASSUMED for Private Transfers: the status names are documented for swaps only, and no
 * status of a private transfer was ever observed (contract section 5, addendum a). An unknown string maps to
 * Unmapped, which never becomes a state, and a hold plus an alert follow. Nothing here can produce Finished
 * from anything but the literal status "finished".
 */
final class ChangeNowStatusMapper
{
    /** ASSUMED. Keys are lower-case provider statuses. */
    private const STATUS_MAP = [
        'new' => NormalizedProviderStatus::Awaiting,          // ASSUMED
        'waiting' => NormalizedProviderStatus::Awaiting,      // ASSUMED
        'confirming' => NormalizedProviderStatus::Confirming, // ASSUMED
        'exchanging' => NormalizedProviderStatus::Exchanging, // ASSUMED
        'verifying' => NormalizedProviderStatus::Verifying,   // ASSUMED (swap meaning: AML/KYC hold)
        'sending' => NormalizedProviderStatus::Sending,       // ASSUMED
        'finished' => NormalizedProviderStatus::Finished,     // ASSUMED
        'failed' => NormalizedProviderStatus::Failed,         // ASSUMED
        'refunded' => NormalizedProviderStatus::Refunded,     // ASSUMED
    ];

    public function normalize(?string $raw): NormalizedProviderStatus
    {
        return self::STATUS_MAP[strtolower(trim((string) $raw))] ?? NormalizedProviderStatus::Unmapped;
    }

    /**
     * @param  array<string, mixed>  $body  decoded by-id answer (amounts already quoted as strings by the adapter)
     *
     * @throws ProviderCallException Malformed when the answer has no usable status or an unparsable amount
     */
    public function map(array $body): StatusSnapshot
    {
        $raw = $body['status'] ?? null;
        if (! is_string($raw) || $raw === '') {
            throw new ProviderCallException(ProviderErrorKind::Malformed, 200, null, 'The provider status answer has no status.');
        }

        return new StatusSnapshot(
            found: true,
            status: $this->normalize($raw),
            rawStatus: substr($raw, 0, 32),
            // ASSUMED field names: v2 amountFrom/amountTo, v1 amountSend/amountReceive.
            amountFrom: $this->amount($body['amountFrom'] ?? $body['amountSend'] ?? null),
            amountTo: $this->amount($body['amountTo'] ?? $body['amountReceive'] ?? null),
            payinHash: $this->text($body['payinHash'] ?? null),
            payoutHash: $this->text($body['payoutHash'] ?? null),
            refundHash: $this->text($body['refundHash'] ?? null),
            payinAddress: $this->text($body['payinAddress'] ?? null),
            payinExtraId: $this->text($body['payinExtraId'] ?? null),
        );
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function amount(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return (string) DecimalString::parse($value, null, false);
        } catch (\Throwable) {
            throw new ProviderCallException(ProviderErrorKind::Malformed, 200, null, 'The provider status answer has an invalid amount.');
        }
    }
}
