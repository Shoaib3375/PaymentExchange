<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use Carbon\CarbonImmutable;

/**
 * Opaque, PII-free description of what is being evaluated.
 *
 * Holds only: subject type and id (order uuid, withdrawal id), asset and network codes, a decimal-string
 * amount, provider id, address hash, ip-bucket hash, ISO country code, timestamps and the source label.
 * No names, emails, id numbers, documents, raw addresses or raw IPs.
 */
final class MonitoringEvent
{
    public const SUBJECT_ORDER = 'order';

    public const SUBJECT_WITHDRAWAL = 'withdrawal';

    public function __construct(
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly string $assetCode,
        public readonly ?string $network,
        public readonly string $amount,
        public readonly ?string $providerId,
        public readonly ?string $addressHash,
        public readonly ?string $ipBucket,
        public readonly ?string $jurisdictionCode,
        public readonly CarbonImmutable $occurredAt,
        public readonly string $source,
        public readonly bool $isGuest = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'asset_code' => $this->assetCode,
            'network' => $this->network,
            'amount' => $this->amount,
            'provider_id' => $this->providerId,
            'address_hash' => $this->addressHash,
            'ip_bucket' => $this->ipBucket,
            'jurisdiction_code' => $this->jurisdictionCode,
            'occurred_at' => $this->occurredAt->toIso8601String(),
            'source' => $this->source,
            'is_guest' => $this->isGuest,
        ];
    }
}
