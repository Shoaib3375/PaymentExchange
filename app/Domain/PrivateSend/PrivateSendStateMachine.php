<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Exceptions\InvalidTransitionException;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\Models\PrivateSendTransferEvent;
use Illuminate\Support\Facades\DB;

/**
 * The single transition map and the only writer of transfers.state. Every state has an idempotent self-edge.
 * Forward jumps from a poll are allowed (a poll can skip an intermediate status). Backward moves are not.
 */
final class PrivateSendStateMachine
{
    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'create_requested' => ['awaiting_deposit', 'create_failed', 'create_unknown'],
        'create_unknown' => ['awaiting_deposit', 'create_failed'],
        'awaiting_deposit' => ['expired', 'deposit_detected', 'processing', 'provider_review', 'payout_pending', 'completed', 'failed', 'refunded'],
        'expired' => ['deposit_detected', 'processing', 'provider_review', 'payout_pending', 'completed', 'failed', 'refunded', 'abandoned'],
        'deposit_detected' => ['processing', 'provider_review', 'payout_pending', 'completed', 'failed', 'refunded'],
        'processing' => ['provider_review', 'payout_pending', 'completed', 'failed', 'refunded'],
        'provider_review' => ['processing', 'payout_pending', 'completed', 'failed', 'refunded'],
        'payout_pending' => ['completed', 'failed', 'refunded'],
        'failed' => ['refund_pending', 'refunded'],
        'refund_pending' => ['refunded', 'failed'],
        'completed' => [],
        'refunded' => [],
        'create_failed' => [],
        'abandoned' => [],
    ];

    public function __construct(private readonly PrivateSendAddressHasher $hasher) {}

    public static function canTransition(TransferState $from, TransferState $to): bool
    {
        return $from === $to || in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true);
    }

    /**
     * Apply a transition under a row lock, write one history row (unless an identical observation exists) and update
     * the given columns in the same transaction.
     *
     * @param  array<string, mixed>  $attributes  extra columns to write with the transition
     * @param  array<string, mixed>  $evidence  already redacted, no addresses, hashes or tx ids
     *
     * @throws InvalidTransitionException when the move is not in the map (nothing is written)
     */
    public function apply(
        PrivateSendTransfer $transfer,
        TransferState $to,
        string $source,
        array $attributes = [],
        ?string $providerStatusRaw = null,
        ?string $actor = null,
        ?string $reasonCode = null,
        array $evidence = [],
        string $eventType = 'state_changed',
        string $dedupeSalt = '',
    ): PrivateSendTransfer {
        return DB::transaction(function () use ($transfer, $to, $source, $attributes, $providerStatusRaw, $actor, $reasonCode, $evidence, $eventType, $dedupeSalt) {
            /** @var PrivateSendTransfer $locked */
            $locked = PrivateSendTransfer::query()->whereKey($transfer->getKey())->lockForUpdate()->firstOrFail();
            $from = TransferState::from($locked->state);

            if (! self::canTransition($from, $to)) {
                throw new InvalidTransitionException("Transition {$from->value} to {$to->value} is not allowed.");
            }

            $changed = $from !== $to;
            $locked->fill($attributes);
            $locked->provider_status_raw = $providerStatusRaw ?? $locked->provider_status_raw;
            if ($changed) {
                $locked->state = $to->value;
                $locked->state_changed_at = now();
                if ($to === TransferState::Completed) {
                    $locked->completed_at = now();
                }
            }
            $locked->save();

            $dedupe = $this->hasher->hmac(
                PrivateSendAddressHasher::CONTEXT_EVENT,
                $locked->id.'|'.$from->value.'|'.$to->value.'|'.($providerStatusRaw ?? '').'|'.$eventType.'|'.$dedupeSalt
            );

            $exists = PrivateSendTransferEvent::query()
                ->where('transfer_id', $locked->id)->where('dedupe_key', $dedupe)->exists();

            if (! $exists && ($changed || $eventType !== 'state_changed')) {
                PrivateSendTransferEvent::create([
                    'transfer_id' => $locked->id,
                    'seq' => (int) PrivateSendTransferEvent::query()->where('transfer_id', $locked->id)->max('seq') + 1,
                    'from_state' => $from->value,
                    'to_state' => $to->value,
                    'event_type' => $eventType,
                    'source' => $source,
                    'provider_status_raw' => $providerStatusRaw,
                    'actor' => $actor,
                    'reason_code' => $reasonCode,
                    'evidence' => $evidence === [] ? null : $evidence,
                    'dedupe_key' => $dedupe,
                    'occurred_at' => now(),
                ]);
            }

            if ($changed) {
                // Disabled by default. Inside this transaction so the event and the state change commit together.
                PrivateSendEventFactory::publishStateChanged($locked, $from->value, $to->value);
            }

            return $locked;
        });
    }
}
