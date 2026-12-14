<?php

declare(strict_types=1);

namespace App\Http\Resources\PrivateSend;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendCopy;
use App\Domain\PrivateSend\PrivateSendMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Explicit whitelist. The recipient is reduced to its last four characters. The pay-in address is shown only
 * while the customer may still send funds, and never for a create that has no confirmed provider transfer.
 *
 * @property PrivateSendTransfer $resource
 */
class TransferResource extends JsonResource
{
    private const PAYIN_VISIBLE = [
        TransferState::AwaitingDeposit, TransferState::DepositDetected, TransferState::Processing,
        TransferState::ProviderReview, TransferState::PayoutPending,
    ];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $t = $this->resource;
        $state = TransferState::from($t->state);

        $data = [
            'id' => $t->uuid,
            'state' => $state->value,
            'asset' => $t->asset_code,
            'network' => $t->network_code,
            'receive_amount' => PrivateSendMoney::display((string) $t->receive_amount),
            'deposit_amount' => PrivateSendMoney::display((string) $t->deposit_amount),
            'recipient' => ['last4' => $t->recipient_last4],
            'deposit_deadline_at' => $t->deposit_deadline_at?->toIso8601String(),
            'state_changed_at' => $t->state_changed_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'message' => $this->messageFor($state),
            'events' => $t->events()
                ->whereIn('event_type', ['create_intent', 'state_changed'])
                ->get(['to_state', 'occurred_at'])
                ->map(fn ($e) => ['state' => $e->to_state, 'at' => $e->occurred_at->toIso8601String()])
                ->values()->all(),
            'notice' => PrivateSendCopy::NOTICE,
        ];

        if (in_array($state, self::PAYIN_VISIBLE, true) && $t->payin_address_enc !== null) {
            $data['payin'] = [
                'address' => $t->payin_address_enc,
                'extra_id' => $t->payin_extra_id_enc,
                'amount' => PrivateSendMoney::display((string) ($t->provider_deposit_amount ?? $t->deposit_amount)),
                'asset' => $t->asset_code,
                'network' => $t->network_code,
            ];
        }

        return $data;
    }

    private function messageFor(TransferState $state): ?string
    {
        return match ($state) {
            TransferState::CreateRequested => 'We are creating your transfer. Do not send funds yet.',
            TransferState::CreateUnknown => PrivateSendCopy::CREATE_UNKNOWN,
            TransferState::CreateFailed => 'The provider could not create this transfer. No deposit address was issued. Request a new quote.',
            TransferState::ProviderReview => PrivateSendCopy::PROVIDER_REVIEW,
            TransferState::Expired => 'The deposit window has ended. Do not send funds to this address.',
            TransferState::Abandoned => 'This transfer was closed. Do not send funds to this address.',
            TransferState::Failed, TransferState::RefundPending => 'The transfer did not complete. A refund may follow. Contact support if you need help.',
            TransferState::Refunded => 'The deposit was refunded.',
            default => null,
        };
    }
}
