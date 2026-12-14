<?php

declare(strict_types=1);

namespace App\Http\Resources\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Operator view. Addresses are masked: last four characters plus the keyed hash. Pay-in address, encrypted
 * columns, transaction hashes and the access token hash are never included.
 *
 * @property PrivateSendTransfer $resource
 */
class AdminTransferResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $t = $this->resource;

        return [
            'id' => $t->uuid,
            'state' => $t->state,
            'owner' => $t->user_id !== null ? ['type' => 'user', 'user_id' => (int) $t->user_id] : ['type' => 'guest'],
            'asset' => $t->asset_code,
            'network' => $t->network_code,
            'provider' => $t->provider,
            'provider_mode' => $t->provider_mode,
            'provider_transfer_id' => $t->provider_transfer_id,
            'provider_status' => $t->provider_status_raw,
            'receive_amount' => PrivateSendMoney::display((string) $t->receive_amount),
            'deposit_amount' => PrivateSendMoney::display((string) $t->deposit_amount),
            'fee_percent' => (string) $t->fee_percent,
            'recipient' => ['last4' => $t->recipient_last4, 'hash' => $t->recipient_hash],
            'pay_in' => ['address_hash' => $t->payin_address_hash],
            'compliance' => ['decision' => $t->compliance_decision, 'driver' => $t->compliance_driver, 'country' => $t->jurisdiction_country],
            'needs_review' => (bool) $t->needs_review,
            'sync' => [
                'errors' => (int) $t->sync_error_count,
                'last_error_kind' => $t->last_sync_error_kind,
                'last_synced_at' => $t->last_synced_at?->toIso8601String(),
                'next_sync_at' => $t->next_sync_at?->toIso8601String(),
            ],
            'created_at' => $t->created_at?->toIso8601String(),
            'state_changed_at' => $t->state_changed_at?->toIso8601String(),
        ];
    }
}
