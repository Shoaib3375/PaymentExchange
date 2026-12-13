<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Models\OutboxEvent;
use Illuminate\Support\Str;

/**
 * Domain events for Private Send, written to the shared outbox only while AGIO_PRIVATE_SEND_OUTBOX_ENABLED is true
 * (default false: the investigation queue receives every event type, so this stays off until that is decided).
 *
 * Same envelope keys as OutboxEventFactory::envelope and Ledger\OutboxTableWriter. The payload carries no address,
 * address hash, token, IP, user id or provider id. Called from PrivateSendStateMachine inside its transaction.
 */
final class PrivateSendEventFactory
{
    public const STATE_CHANGED = 'private_send.transfer.state_changed';

    /** @return array<string, mixed> */
    public static function stateChanged(PrivateSendTransfer $transfer, string $fromState, string $toState): array
    {
        $eventId = (string) Str::uuid();

        return [
            'event_id' => $eventId,
            'event_type' => self::STATE_CHANGED,
            'event_version' => '1.0',
            'occurred_at' => now()->toIso8601ZuluString(),
            'producer' => 'agio-paymentexchange',
            'correlation_id' => (string) Str::uuid(),
            'causation_id' => null,
            'entity' => ['type' => 'private_send_transfer', 'id' => (string) $transfer->uuid],
            'data' => [
                'transfer_uuid' => (string) $transfer->uuid,
                'asset' => (string) $transfer->asset_code,
                'network' => (string) $transfer->network_code,
                'receive_amount' => PrivateSendMoney::display((string) $transfer->receive_amount),
                'provider_mode' => (string) $transfer->provider_mode,
                'from_state' => $fromState,
                'to_state' => $toState,
            ],
        ];
    }

    /** Insert into outbox_events when enabled. Returns true when a row was written. */
    public static function publishStateChanged(PrivateSendTransfer $transfer, string $fromState, string $toState): bool
    {
        if (! PrivateSendFlags::outboxEnabled()) {
            return false;
        }
        $envelope = self::stateChanged($transfer, $fromState, $toState);
        OutboxEvent::query()->create([
            'event_id' => $envelope['event_id'],
            'event_type' => $envelope['event_type'],
            'payload' => $envelope,
        ]);

        return true;
    }

    /** @return array<string, array<string, mixed>> */
    public static function schemas(): array
    {
        return [
            self::STATE_CHANGED => [
                'current_version' => '1.0',
                'compatible_versions' => ['1.0'],
                'description' => 'A Private Send transfer changed state. No address, token or user data.',
            ],
        ];
    }
}
