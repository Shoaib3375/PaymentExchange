<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\Money\DecimalString;
use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\CreateTransferInput;
use App\Domain\PrivateSend\Dto\TransferCreateOutcome;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Exceptions\ComplianceDeniedException;
use App\Domain\PrivateSend\Exceptions\LiveCreateLockedException;
use App\Domain\PrivateSend\Exceptions\PrivateSendRequestException;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Exceptions\QuoteExpiredException;
use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\Models\PrivateSendTransferEvent;
use App\Domain\PrivateSend\Providers\PrivateSendProviderResolver;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Intent-first create (proposal 5.5).
 *   A  validate and screen (no lock)
 *   B  one transaction: lock the quote, insert the transfer as create_requested, consume the quote, write the intent
 *   C  claim: UPDATE create_attempted_at WHERE it is still null. Only the process that wins the claim posts.
 *   D  persist the outcome. Anything without a definitive answer becomes create_unknown, never a retry.
 * A replay with an identical request returns the existing transfer and never posts again.
 */
final class PrivateSendTransferService
{
    public function __construct(
        private readonly PrivateSendAssetCatalog $catalog,
        private readonly PrivateSendProviderResolver $resolver,
        private readonly PrivateSendComplianceGate $gate,
        private readonly PrivateSendAddressHasher $hasher,
        private readonly PrivateSendAccessTokenService $tokens,
        private readonly PrivateSendStateMachine $machine,
        private readonly PrivateSendReconciliationService $reconciliation,
        private readonly PrivateSendCallContext $context,
    ) {}

    /** Quote lookup with ownership. Wrong owner, wrong token and unknown id are indistinguishable (null). */
    public function findOwnedQuote(string $uuid, ?User $user, ?string $guestToken): ?PrivateSendQuote
    {
        $quote = preg_match('/\A[0-9a-fA-F-]{36}\z/', $uuid) === 1
            ? PrivateSendQuote::query()->where('uuid', $uuid)->first()
            : null;

        if ($user !== null) {
            return $quote !== null && $quote->user_id !== null && (int) $quote->user_id === (int) $user->id ? $quote : null;
        }

        // One hash and one constant-time compare whether or not the quote exists.
        $matches = $this->tokens->matches($guestToken, $quote?->access_token_hash);

        return $matches && $quote !== null ? $quote : null;
    }

    public function findOwnedTransfer(string $uuid, ?User $user, ?string $guestToken): ?PrivateSendTransfer
    {
        $transfer = preg_match('/\A[0-9a-fA-F-]{36}\z/', $uuid) === 1
            ? PrivateSendTransfer::query()->where('uuid', $uuid)->first()
            : null;

        if ($user !== null) {
            return $transfer !== null && $transfer->user_id !== null && (int) $transfer->user_id === (int) $user->id ? $transfer : null;
        }
        $matches = $this->tokens->matches($guestToken, $transfer?->access_token_hash);

        return $matches && $transfer !== null ? $transfer : null;
    }

    /** Keyed hash of the identity of a create request. Equal input gives an equal fingerprint. */
    public function fingerprint(PrivateSendQuote $quote, CreateTransferInput $in): string
    {
        $net = (string) $quote->network_code;
        $part = fn (?string $v): string => ($v === null || $v === '') ? '' : $this->hasher->hash($v, $net);

        return $this->hasher->hmac(PrivateSendAddressHasher::CONTEXT_FINGERPRINT, implode('|', [
            $quote->uuid,
            $part($in->recipientAddress),
            $part($in->recipientExtraId),
            $part($in->refundAddress),
            $part($in->refundExtraId),
        ]));
    }

    /**
     * @throws PrivateSendRequestException|ComplianceDeniedException|QuoteExpiredException|LiveCreateLockedException
     */
    public function create(CreateTransferInput $in): TransferCreateOutcome
    {
        $quote = $this->findOwnedQuote($in->quoteUuid, $in->user, $in->guestToken);
        if ($quote === null) {
            throw new PrivateSendRequestException('NOT_FOUND', 'Not found.', 404);
        }
        $fingerprint = $this->fingerprint($quote, $in);

        // Replay or conflict comes before any expiry or mode check: a lost response must be recoverable.
        $existing = PrivateSendTransfer::query()->where('quote_id', $quote->id)->first();
        if ($existing !== null) {
            return $this->replay($existing, $fingerprint, $quote, $in);
        }

        if ($quote->provider_mode !== PrivateSendFlags::mode()) {
            throw new PrivateSendRequestException('PRIVATE_SEND_QUOTE_MODE_MISMATCH', 'This quote was issued in a different mode. Request a new quote.', 409);
        }
        $this->assertQuoteUsable($quote);

        $asset = $this->catalog->find((string) $quote->asset_code, (string) $quote->network_code);
        if ($asset === null) {
            throw new PrivateSendRequestException('PRIVATE_SEND_ASSET_UNSUPPORTED', 'This asset is not available for private send.');
        }
        if ($quote->fee_level === 'warning' && ! $in->acknowledgeFee) {
            throw new PrivateSendRequestException('PRIVATE_SEND_FEE_NOT_ACKNOWLEDGED', 'Please confirm that you accept the fee.');
        }
        $this->validateRecipient($asset, $in);

        $recipientHash = $this->hasher->hash($in->recipientAddress, (string) $quote->network_code);
        if (PrivateSendTransfer::query()->where('payin_address_hash', $recipientHash)->exists()) {
            throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'This recipient address cannot be used.');
        }

        $decision = $this->gate->evaluate($this->gate->subjectFor(
            (string) $quote->uuid, $recipientHash, (string) $quote->asset_code, (string) $quote->network_code, $in->country
        ));
        if ($decision->isPause()) {
            throw new ComplianceDeniedException;
        }

        // Fail before any state is written when the live lock is closed. The adapter checks again.
        $provider = $this->resolver->resolveForCreate($quote->user_id !== null ? (int) $quote->user_id : null, $quote->user_id === null);

        try {
            $transfer = $this->insertIntent($quote, $in, $fingerprint, $recipientHash, $decision->driver, (string) ($decision->detail ?? ''));
        } catch (UniqueConstraintViolationException) {
            // Lost the race on the unique quote_id: the winner's transfer is the answer.
            $winner = PrivateSendTransfer::query()->where('quote_id', $quote->id)->firstOrFail();

            return $this->replay($winner, $fingerprint, $quote, $in);
        }

        return $this->attempt($transfer, $quote, $in, $provider, 201);
    }

    private function replay(PrivateSendTransfer $existing, string $fingerprint, PrivateSendQuote $quote, CreateTransferInput $in): TransferCreateOutcome
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw new PrivateSendRequestException('PRIVATE_SEND_QUOTE_ALREADY_USED', 'This quote has already been used.', 409);
        }
        $state = TransferState::from($existing->state);

        // Intent was recorded but no process claimed the create (it died between B and C): finish it, once.
        if ($state === TransferState::CreateRequested && $existing->create_attempted_at === null) {
            $provider = $this->resolver->resolveForCreate($existing->user_id !== null ? (int) $existing->user_id : null, $existing->user_id === null);

            return $this->attempt($existing, $quote, $in, $provider, 200);
        }
        if ($state === TransferState::CreateFailed) {
            throw new PrivateSendRequestException('PRIVATE_SEND_CREATE_REFUSED', 'The provider could not create this transfer. Request a new quote.', 502);
        }

        return new TransferCreateOutcome($existing, in_array($state, [TransferState::CreateRequested, TransferState::CreateUnknown], true) ? 202 : 200);
    }

    private function assertQuoteUsable(PrivateSendQuote $quote): void
    {
        if ($quote->status === 'consumed') {
            throw new PrivateSendRequestException('PRIVATE_SEND_QUOTE_ALREADY_USED', 'This quote has already been used.', 409);
        }
        if ($quote->status !== 'active' || $quote->expires_at->isPast()) {
            throw new QuoteExpiredException;
        }
    }

    /** @param array<string, mixed> $asset */
    private function validateRecipient(array $asset, CreateTransferInput $in): void
    {
        if (! $this->catalog->addressLooksValid($asset, $in->recipientAddress)) {
            throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'The recipient address is not valid for this network.');
        }
        $memo = (string) ($asset['memo'] ?? 'none');
        $extra = $in->recipientExtraId ?? '';
        if ($memo === 'required' && $extra === '') {
            throw new PrivateSendRequestException('PRIVATE_SEND_MEMO_REQUIRED', 'This network needs a memo or tag.');
        }
        if ($memo === 'none' && $extra !== '') {
            throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'This network does not use a memo or tag.');
        }
        if ($in->refundAddress !== null && $in->refundAddress !== '') {
            if (! $this->catalog->addressLooksValid($asset, $in->refundAddress)) {
                throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'The refund address is not valid for this network.');
            }
            if ($memo === 'none' && ($in->refundExtraId ?? '') !== '') {
                throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'This network does not use a memo or tag.');
            }
        } elseif (($in->refundExtraId ?? '') !== '') {
            throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'A refund memo needs a refund address.');
        }
    }

    private function insertIntent(PrivateSendQuote $quote, CreateTransferInput $in, string $fingerprint, string $recipientHash, string $driver, string $complianceRef): PrivateSendTransfer
    {
        return DB::transaction(function () use ($quote, $in, $fingerprint, $recipientHash, $driver, $complianceRef) {
            /** @var PrivateSendQuote $locked */
            $locked = PrivateSendQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            if (PrivateSendTransfer::query()->where('quote_id', $locked->id)->exists()) {
                throw new UniqueConstraintViolationException('pgsql', 'quote already has a transfer', [], new \Exception('replay'));
            }
            $this->assertQuoteUsable($locked);

            $net = (string) $locked->network_code;
            $transfer = PrivateSendTransfer::create([
                'quote_id' => $locked->id,
                'user_id' => $locked->user_id,
                'access_token_hash' => $locked->access_token_hash,
                'provider' => $locked->provider,
                'provider_mode' => $locked->provider_mode,
                'asset_code' => $locked->asset_code,
                'network_code' => $locked->network_code,
                'provider_ticker' => $locked->provider_ticker,
                'provider_network' => $locked->provider_network,
                'receive_amount' => $locked->receive_amount,
                'deposit_amount' => $locked->deposit_amount,
                'fee_percent' => $locked->fee_percent,
                'recipient_address_enc' => $in->recipientAddress,
                'recipient_extra_id_enc' => $this->nullIfEmpty($in->recipientExtraId),
                'recipient_hash' => $recipientHash,
                'recipient_last4' => $this->hasher->last4($in->recipientAddress),
                'refund_address_enc' => $this->nullIfEmpty($in->refundAddress),
                'refund_extra_id_enc' => $this->nullIfEmpty($in->refundExtraId),
                'refund_hash' => $this->nullIfEmpty($in->refundAddress) === null ? null : $this->hasher->hash((string) $in->refundAddress, $net),
                'state' => TransferState::CreateRequested->value,
                'jurisdiction_country' => $in->country ?? $locked->country_code,
                'compliance_decision' => 'cleared',
                'compliance_driver' => mb_substr($driver, 0, 32),
                'compliance_ref' => $complianceRef === '' ? null : mb_substr($complianceRef, 0, 64),
                'compliance_checked_at' => now(),
                'request_fingerprint' => $fingerprint,
                'ip_bucket_hash' => $locked->ip_bucket_hash,
            ])->refresh();

            $locked->forceFill(['status' => 'consumed', 'consumed_at' => now()])->save();

            PrivateSendTransferEvent::create([
                'transfer_id' => $transfer->id,
                'seq' => 1,
                'from_state' => null,
                'to_state' => TransferState::CreateRequested->value,
                'event_type' => 'create_intent',
                'source' => 'internal',
                'reason_code' => 'intent_recorded',
                'dedupe_key' => $this->hasher->hmac(PrivateSendAddressHasher::CONTEXT_EVENT, $transfer->id.'|create_intent'),
                'occurred_at' => now(),
            ]);

            return $transfer;
        });
    }

    private function attempt(PrivateSendTransfer $transfer, PrivateSendQuote $quote, CreateTransferInput $in, PrivateSendProviderInterface $provider, int $successStatus): TransferCreateOutcome
    {
        // C: claim. Exactly one process sees an affected row count of 1 and may post.
        $claimed = DB::table('private_send_transfers')
            ->where('id', $transfer->id)->whereNull('create_attempted_at')->where('state', TransferState::CreateRequested->value)
            ->update(['create_attempted_at' => now()]);
        if ($claimed !== 1) {
            return new TransferCreateOutcome($transfer->refresh(), 202);
        }
        $transfer->refresh();

        $this->context->set((int) $quote->id, (int) $transfer->id);
        $request = new CreateRequest(
            ticker: (string) $quote->provider_ticker,
            network: (string) $quote->provider_network,
            toAmount: PrivateSendMoney::plain((string) $quote->receive_amount),
            address: $in->recipientAddress,
            rateId: (string) $quote->provider_rate_id,
            extraId: $this->nullIfEmpty($in->recipientExtraId),
            refundAddress: $this->nullIfEmpty($in->refundAddress),
            refundExtraId: $this->nullIfEmpty($in->refundExtraId),
            endUserIp: $in->ip,
            ownerUserId: $quote->user_id !== null ? (int) $quote->user_id : null,
            ownerIsGuest: $quote->user_id === null,
        );

        try {
            $result = $provider->create($request);
        } catch (LiveCreateLockedException) {
            // Nothing was sent: the lock closed between the check and the call.
            $this->failDefinitively($transfer, 'live_create_locked', ProviderErrorKind::Forbidden);
            throw new PrivateSendRequestException('PRIVATE_SEND_CREATE_REFUSED', 'The provider could not create this transfer. Request a new quote.', 502);
        } catch (ProviderCallException $e) {
            if ($e->kind->provesCreateNotCreated()) {
                $this->failDefinitively($transfer, $e->kind->value, $e->kind);
                if ($e->kind === ProviderErrorKind::RecipientInvalid) {
                    throw new PrivateSendRequestException('PRIVATE_SEND_RECIPIENT_INVALID', 'The provider rejected the recipient address.');
                }
                throw new PrivateSendRequestException('PRIVATE_SEND_CREATE_REFUSED', 'The provider could not create this transfer. Request a new quote.', 502);
            }

            return $this->markUnknown($transfer, $e->kind->value);
        } catch (Throwable $e) {
            Log::error('private_send.create.unexpected', ['error_class' => $e::class]);

            return $this->markUnknown($transfer, 'unexpected_error');
        } finally {
            $this->context->clear();
        }

        return $this->persistSuccess($transfer, $quote, $result, $successStatus);
    }

    private function persistSuccess(PrivateSendTransfer $transfer, PrivateSendQuote $quote, CreateResult $result, int $successStatus): TransferCreateOutcome
    {
        try {
            $updated = DB::transaction(function () use ($transfer, $result) {
                return $this->machine->apply(
                    $transfer,
                    TransferState::AwaitingDeposit,
                    'internal',
                    [
                        'provider_transfer_id' => $result->providerTransferId,
                        'payin_address_enc' => $result->payinAddress,
                        'payin_extra_id_enc' => $result->payinExtraId,
                        'payin_address_hash' => $this->hasher->hash($result->payinAddress, (string) $transfer->network_code),
                        'provider_deposit_amount' => $result->fromAmount,
                        'provider_receive_amount' => $result->toAmount,
                        'create_completed_at' => now(),
                        'deposit_deadline_at' => now()->addHours((int) config('private_send.transfer.deposit_window_hours', 24)),
                        'next_sync_at' => now()->addSeconds(30),
                    ],
                    reasonCode: 'provider_created',
                );
            });
        } catch (Throwable $e) {
            // The provider created it but we could not store it (for example a duplicate pay-in address).
            Log::error('private_send.create.persist_failed', ['error_class' => $e::class, 'transfer' => $transfer->uuid]);

            return $this->markUnknown($transfer->refresh(), 'persist_failed');
        }

        $this->checkAmounts($updated, $quote, $result);

        return new TransferCreateOutcome($updated->refresh(), $successStatus);
    }

    private function checkAmounts(PrivateSendTransfer $transfer, PrivateSendQuote $quote, CreateResult $result): void
    {
        try {
            $same = DecimalString::parse($result->fromAmount)->compareTo(DecimalString::parse((string) $quote->deposit_amount)) === 0
                && DecimalString::parse($result->toAmount)->compareTo(DecimalString::parse((string) $quote->receive_amount)) === 0;
        } catch (Throwable) {
            $same = false;
        }
        if (! $same) {
            $transfer->forceFill(['needs_review' => true])->save();
            $this->reconciliation->open($transfer, ReconciliationKind::AmountMismatch, 'high', [
                'quote_deposit' => (string) $quote->deposit_amount,
                'provider_deposit' => $result->fromAmount,
                'quote_receive' => (string) $quote->receive_amount,
                'provider_receive' => $result->toAmount,
            ]);
        }
    }

    private function failDefinitively(PrivateSendTransfer $transfer, string $reason, ProviderErrorKind $kind): void
    {
        $this->machine->apply($transfer, TransferState::CreateFailed, 'internal', [], null, null, $reason, ['kind' => $kind->value]);
    }

    private function markUnknown(PrivateSendTransfer $transfer, string $reason): TransferCreateOutcome
    {
        $updated = $this->machine->apply($transfer, TransferState::CreateUnknown, 'internal', [], null, null, $reason, ['reason' => $reason]);
        $this->reconciliation->open($updated, ReconciliationKind::CreateUnknown, 'critical', ['reason' => $reason]);

        return new TransferCreateOutcome($updated->refresh(), 202);
    }

    private function nullIfEmpty(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }
}
