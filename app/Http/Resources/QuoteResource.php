<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API representation of a Quote.
 *
 * Matches the response shape specified in 11_api_contracts.md:
 *   quote_id, sell_asset, buy_asset, sell_amount, receive_amount, fee, expires_at
 *
 * Extended with cost components for full transparency.
 */
class QuoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->user()?->is_admin;

        return [
            // Public-facing UUID (not the integer PK)
            'quote_id'        => $this->uuid,
            // User (admin only)
            'user' => $this->when($isAdmin && $this->relationLoaded('user'), fn () => [
                'id'    => $this->user?->id,
                'name'  => $this->user?->name,
                'email' => $this->user?->email,
            ]),

            // Asset pair
            'sell_asset'      => $this->sellCurrency?->code,
            'buy_asset'       => $this->buyCurrency?->code,

            // Network selection
            'sell_network'    => $this->sellNetwork?->identifier,
            'buy_network'     => $this->buyNetwork?->identifier,

            // Amounts
            'sell_amount'     => $this->sell_amount,
            'receive_amount'  => $this->buy_amount,
            'fee'             => $this->fee_amount,
            'fee_percent'     => $this->fee_percent,
            'platform_fee'    => $this->platform_fee ?? '0.00000000',
            'rate'            => $this->rate,

            // Cost breakdown (transparent pricing per 01_business_model.md)
            'network_cost'    => $this->network_cost,

            // Provider fields (null until Step 4)
            'provider_quote_id'            => $this->when($isAdmin, $this->provider_quote_id),

            // Selected provider (shown to all users — transparency, not a secret)
            'selected_provider_identifier' => $this->selected_provider_identifier,

            // All providers that were queried (shown to authenticated users for transparency)
            'providers_tried' => $this->providers_tried ?? [],

            // Provider comparison snapshot (authenticated users — breakdown by provider)
            'provider_quotes_snapshot' => $this->when(
                $request->user() !== null,
                fn () => $this->provider_quotes_snapshot ?? []
            ),

            // Lifecycle
            'status'          => $this->status,
            'expires_at'      => $this->expires_at?->toIso8601String(),
            'seconds_until_expiry' => $this->secondsUntilExpiry(),
            'accepted_at'     => $this->accepted_at?->toIso8601String(),

            // Audit fields (admin only)
            'pricing_version' => $this->when($isAdmin, $this->pricing_version),
            'created_at'      => $this->when($isAdmin, $this->created_at?->toIso8601String()),
        ];
    }
}
