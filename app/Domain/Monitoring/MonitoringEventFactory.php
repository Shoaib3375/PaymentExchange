<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use App\Models\Order;
use Carbon\CarbonImmutable;

/**
 * Builds the PII-free MonitoringEvent from existing rows. Read-only.
 */
final class MonitoringEventFactory
{
    public static function fromOrder(Order $order, string $source): MonitoringEvent
    {
        $order->loadMissing(['sellCurrency', 'sellNetwork']);
        $network = $order->sellNetwork?->identifier;

        return new MonitoringEvent(
            subjectType: MonitoringEvent::SUBJECT_ORDER,
            subjectId: (string) $order->uuid,
            assetCode: strtoupper((string) ($order->sellCurrency?->code ?? '')),
            network: $network !== null ? (string) $network : null,
            amount: (string) $order->sell_amount,
            providerId: $order->provider_id !== null ? (string) $order->provider_id : null,
            addressHash: SubjectHasher::address($order->destination_address, $network),
            ipBucket: SubjectHasher::ipBucket($order->created_from_ip),
            jurisdictionCode: $order->created_from_country !== null && $order->created_from_country !== ''
                ? strtoupper((string) $order->created_from_country) : null,
            occurredAt: CarbonImmutable::now(),
            source: $source,
            isGuest: $order->user_id === null,
        );
    }
}
