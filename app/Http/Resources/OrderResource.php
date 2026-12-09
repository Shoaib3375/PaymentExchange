<?php

namespace App\Http\Resources;

use App\Services\OrderManualReviewService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API representation of an Order.
 *
 * Matches the order response shape from 11_api_contracts.md:
 *   status, amounts, deposit instructions, settlement information when available.
 */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->user()?->is_admin;

        // Guest manual review (flag fintech.guest.manual_review.enabled, default OFF): additive fields only.
        $reviewFlag = OrderManualReviewService::enabled() && $this->user_id === null;
        $inReview   = $reviewFlag && OrderManualReviewService::isInReview($this->resource);

        $data = [
            'order_id'   => $this->uuid,

            // User (admin only)
            'user' => $this->when($isAdmin && $this->user_id !== null && $this->relationLoaded('user'), fn () => [
                'id'    => $this->user?->id,
                'name'  => $this->user?->name,
                'email' => $this->user?->email,
            ]),

            // Asset pair
            'sell_asset'  => $this->sellCurrency?->code,
            'buy_asset'   => $this->buyCurrency?->code,
            'sell_network'=> $this->sellNetwork?->identifier,
            'buy_network' => $this->buyNetwork?->identifier,

            // Amounts (locked from quote — never re-priced)
            'sell_amount' => $this->sell_amount,
            'buy_amount'  => $this->buy_amount,
            'fee_amount'  => $this->fee_amount,
            'rate'        => $this->rate,

            // Deposit instructions (shown once order is created)
            'deposit_instructions' => $this->when(
                $this->deposit_address !== null && ! $inReview,
                fn () => [
                    'address'    => $this->deposit_address,
                    'asset'      => $this->sellCurrency?->code,
                    'network'    => $this->sellNetwork?->identifier,
                    'amount'     => $this->sell_amount,
                    'memo'       => $this->destination_memo,
                ]
            ),

            // Deposit status
            'deposit_txid'          => $this->deposit_txid,
            'deposit_confirmations' => $this->deposit_confirmations,
            'deposit_detected_at'   => $this->deposit_detected_at?->toIso8601String(),
            'deposit_confirmed_at'  => $this->deposit_confirmed_at?->toIso8601String(),

            // Settlement
            'settlement_txid'       => $this->settlement_txid,
            'provider_executed_at'  => $this->provider_executed_at?->toIso8601String(),
            'completed_at'          => $this->completed_at?->toIso8601String(),

            // Status
            'status'                => $this->status,
            'risk_status'           => $this->when($isAdmin, $this->risk_status),
            'reconciliation_status' => $this->when($isAdmin, $this->reconciliation_status),

            // Quote link
            'quote_id'              => $this->quote?->uuid,
            // Provider chosen on the quote (no silent switching)
            'provider'              => $this->quote?->selected_provider_identifier,
            'is_guest'              => $this->user_id === null,

            // Idempotency key — shown to authenticated order owner for support reference
            'idempotency_key'       => $this->when(! $isAdmin, $this->user_id === null ? null : $this->idempotency_key),

            // Events (only in show response, not in list)
            'events' => $this->when(
                $this->relationLoaded('events'),
                fn () => $this->events->map(fn ($e) => [
                    'from_status' => $e->from_status,
                    'to_status'   => $e->to_status,
                    'actor_type'  => $e->actor_type,
                    'reason'      => $e->reason,
                    'occurred_at' => $e->created_at?->toIso8601String(),
                ])
            ),

            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($reviewFlag) {
            $data['manual_review']             = $inReview;
            $data['manual_review_reason']      = ($inReview || $isAdmin) ? ($isAdmin ? $this->manual_review_reason : OrderManualReviewService::outwardReason($this->manual_review_reason)) : null;
            $data['manual_review_message_key'] = $inReview ? OrderManualReviewService::messageKey($this->manual_review_reason) : null;
            if ($isAdmin) {
                $data['manual_review_at'] = $this->manual_review_at?->toIso8601String();
            }
        }

        return $data;
    }
}
