<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\Money\DecimalString;
use App\Domain\PrivateSend\Dto\StatusSnapshot;
use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Exceptions\InvalidTransitionException;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\Providers\PrivateSendProviderResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * One status poll of one transfer. The only code that turns a provider answer into a state change.
 *
 * Rules (proposal 4.2, 4.3):
 *  - a state changes only through PrivateSendStateMachine, and only forward;
 *  - an unmapped status holds the transfer, opens a high record and alerts. It never becomes completed;
 *  - a backward answer is refused and recorded as provider_regression;
 *  - completed is reached only from a server-side read that says finished.
 */
final class PrivateSendStatusSynchronizer
{
    public const PROVIDER_LIMIT_KEY = 'private-send-provider';

    public function __construct(
        private readonly PrivateSendProviderResolver $resolver,
        private readonly PrivateSendStateMachine $machine,
        private readonly PrivateSendPollScheduler $scheduler,
        private readonly PrivateSendReconciliationService $reconciliation,
        private readonly PrivateSendCallContext $context,
    ) {}

    public function sync(PrivateSendTransfer $transfer): void
    {
        $state = TransferState::from($transfer->state);
        if (! $state->isPollable() || $transfer->provider_transfer_id === null) {
            $this->release($transfer, null);

            return;
        }

        // Self-imposed provider budget for the real adapter: well below the documented 30 requests per second.
        if ($transfer->provider_mode === PrivateSendFlags::MODE_LIVE
            && ! RateLimiter::attempt(self::PROVIDER_LIMIT_KEY, (int) config('private_send.provider.max_calls_per_second', 5), fn () => true, 1)) {
            $this->release($transfer, CarbonImmutable::now()->addSeconds(random_int(2, 6)));

            return;
        }

        $this->context->set((int) $transfer->quote_id, (int) $transfer->id);
        try {
            $snapshot = $this->resolver->forStatus((string) $transfer->provider_mode)->fetchStatus((string) $transfer->provider_transfer_id);
        } catch (ProviderCallException $e) {
            $this->onProviderError($transfer, $state, $e);

            return;
        } catch (Throwable $e) {
            Log::error('private_send.sync.unexpected', ['transfer' => $transfer->uuid, 'error_class' => $e::class]);
            $this->recordError($transfer, $state, 'unexpected', null);

            return;
        } finally {
            $this->context->clear();
        }

        if (! $snapshot->found) {
            $this->onNotFound($transfer, $state);

            return;
        }
        if ($snapshot->status === NormalizedProviderStatus::Unmapped) {
            $this->onUnmapped($transfer, $state, $snapshot);

            return;
        }

        $target = $snapshot->status->toTransferState();
        if ($target === null) {
            $this->onUnmapped($transfer, $state, $snapshot);

            return;
        }
        $this->onMapped($transfer, $state, $target, $snapshot);
    }

    private function onMapped(PrivateSendTransfer $transfer, TransferState $from, TransferState $target, StatusSnapshot $snapshot): void
    {
        // Our own deposit clock expired the transfer. The provider still saying "waiting" is not news.
        if ($from === TransferState::Expired && $target === TransferState::AwaitingDeposit) {
            $this->release($transfer, $this->nextSync($from, $transfer, 0), ['last_synced_at' => now(), 'sync_error_count' => 0, 'last_sync_error_kind' => null]);

            return;
        }

        if (! PrivateSendStateMachine::canTransition($from, $target)) {
            $this->onRegression($transfer, $from, $snapshot);

            return;
        }

        $attributes = array_filter([
            'amount_received_observed' => $snapshot->amountFrom,
            'amount_paid_out_observed' => $target === TransferState::Completed ? $snapshot->amountTo : null,
            'payin_txid_enc' => $snapshot->payinHash,
            'payout_txid_enc' => $snapshot->payoutHash,
            'refund_txid_enc' => $snapshot->refundHash,
        ], fn ($v) => $v !== null);
        $attributes += [
            'last_synced_at' => now(),
            'sync_error_count' => 0,
            'last_sync_error_kind' => null,
            'sync_locked_until' => null,
            'next_sync_at' => $this->nextSyncFor($target, $transfer),
        ];

        try {
            $updated = $this->machine->apply(
                $transfer, $target, 'poll', $attributes, $snapshot->rawStatus,
                reasonCode: 'provider_status', evidence: ['provider_status' => $snapshot->rawStatus],
                // A real change always gets a history row, even when it repeats an older provider-review flip.
                dedupeSalt: (string) now()->valueOf(),
            );
        } catch (InvalidTransitionException) {
            $this->onRegression($transfer, $from, $snapshot);

            return;
        }

        if ($target === TransferState::Completed) {
            $this->checkCompletion($updated, $snapshot);
        }
    }

    private function checkCompletion(PrivateSendTransfer $transfer, StatusSnapshot $snapshot): void
    {
        if ($snapshot->payoutHash === null) {
            $this->reconciliation->open($transfer, ReconciliationKind::PayoutEvidenceMissing, 'medium', ['note' => 'finished without a payout hash']);
        }
        if ($snapshot->amountTo !== null) {
            try {
                $expected = DecimalString::parse((string) ($transfer->provider_receive_amount ?? $transfer->receive_amount));
                if (DecimalString::parse($snapshot->amountTo)->compareTo($expected) !== 0) {
                    $transfer->forceFill(['needs_review' => true])->save();
                    $this->reconciliation->open($transfer, ReconciliationKind::AmountMismatch, 'high', [
                        'expected_receive' => (string) $expected, 'observed_receive' => $snapshot->amountTo,
                    ]);
                }
            } catch (Throwable) {
                // An unreadable amount on a completed transfer is a review item, not a crash.
                $this->reconciliation->open($transfer, ReconciliationKind::AmountMismatch, 'high', ['note' => 'unreadable amount']);
            }
        }
    }

    private function onUnmapped(PrivateSendTransfer $transfer, TransferState $state, StatusSnapshot $snapshot): void
    {
        $this->release($transfer, CarbonImmutable::now()->addSeconds($this->scheduler->jitter(300)), [
            'provider_status_raw' => $snapshot->rawStatus !== null ? substr($snapshot->rawStatus, 0, 32) : null,
            'needs_review' => true,
            'last_synced_at' => now(),
        ]);
        $this->reconciliation->open($transfer->refresh(), ReconciliationKind::StatusUnmapped, 'high', ['provider_status' => $snapshot->rawStatus, 'state' => $state->value]);
    }

    private function onRegression(PrivateSendTransfer $transfer, TransferState $from, StatusSnapshot $snapshot): void
    {
        $this->release($transfer, $this->nextSync($from, $transfer, 0), ['last_synced_at' => now(), 'needs_review' => true]);
        $this->reconciliation->open($transfer->refresh(), ReconciliationKind::ProviderRegression, 'critical', [
            'current_state' => $from->value, 'provider_status' => $snapshot->rawStatus,
        ]);
    }

    private function onNotFound(PrivateSendTransfer $transfer, TransferState $state): void
    {
        $errors = (int) $transfer->sync_error_count + 1;
        $this->release($transfer, $this->nextSync($state, $transfer, $errors), [
            'sync_error_count' => $errors, 'last_sync_error_kind' => ProviderErrorKind::NotFound->value, 'last_synced_at' => now(),
        ]);
        $this->reconciliation->open($transfer->refresh(), ReconciliationKind::StatusNotFound, 'medium', ['state' => $state->value]);
    }

    private function onProviderError(PrivateSendTransfer $transfer, TransferState $state, ProviderCallException $e): void
    {
        if (in_array($e->kind, [ProviderErrorKind::Auth, ProviderErrorKind::Forbidden], true)) {
            // The key or its permissions are wrong. Hammering will not help: back off 15 minutes and alert.
            $this->release($transfer, CarbonImmutable::now()->addMinutes(15), [
                'sync_error_count' => (int) $transfer->sync_error_count + 1, 'last_sync_error_kind' => $e->kind->value,
            ]);
            $this->reconciliation->open($transfer->refresh(), ReconciliationKind::ProviderAuthFailure, 'critical', ['kind' => $e->kind->value]);

            return;
        }
        $this->recordError($transfer, $state, $e->kind->value, $e->kind === ProviderErrorKind::RateLimited ? ($e->retryAfterSeconds ?? 60) : null);
    }

    private function recordError(PrivateSendTransfer $transfer, TransferState $state, string $kind, ?int $retryAfter): void
    {
        $errors = (int) $transfer->sync_error_count + 1;
        $next = $this->scheduler->next($state, $this->ageSeconds($state, $transfer), $errors, CarbonImmutable::now(), $retryAfter);
        $this->release($transfer, $next, ['sync_error_count' => $errors, 'last_sync_error_kind' => $kind]);
    }

    private function nextSync(TransferState $state, PrivateSendTransfer $transfer, int $errors): ?CarbonImmutable
    {
        return $this->scheduler->next($state, $this->ageSeconds($state, $transfer), $errors, CarbonImmutable::now());
    }

    private function nextSyncFor(TransferState $target, PrivateSendTransfer $transfer): ?CarbonImmutable
    {
        // A fresh state starts its own age.
        return $this->scheduler->next($target, $target === TransferState::AwaitingDeposit ? $this->ageSeconds($target, $transfer) : 0, 0, CarbonImmutable::now());
    }

    private function ageSeconds(TransferState $state, PrivateSendTransfer $transfer): int
    {
        $since = $state === TransferState::AwaitingDeposit ? $transfer->created_at : $transfer->state_changed_at;

        return max(0, (int) ($since?->diffInSeconds(now(), true) ?? 0));
    }

    /**
     * Clear the lease and set the next poll time (null stops polling). Extra columns are written in the same UPDATE.
     *
     * @param  array<string, mixed>  $extra
     */
    private function release(PrivateSendTransfer $transfer, ?CarbonImmutable $next, array $extra = []): void
    {
        $transfer->forceFill(array_merge($extra, ['sync_locked_until' => null, 'next_sync_at' => $next]))->save();
    }
}
