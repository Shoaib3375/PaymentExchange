<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LiquidityProviderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                     => $this->id,
            'identifier'             => $this->identifier,
            'legal_name'             => $this->legal_name,
            'jurisdiction'           => $this->jurisdiction,
            'status'                 => $this->status,
            'risk_rating'            => $this->risk_rating,
            'contract_reference'     => $this->contract_reference,
            'max_unsettled_exposure' => $this->max_unsettled_exposure,
            'max_daily_volume'       => $this->max_daily_volume,
            'active'                 => $this->active,
            'circuit_open'           => $this->circuit_open,
            'circuit_open_until'     => $this->circuit_open_until?->toIso8601String(),
            'consecutive_failures'   => $this->consecutive_failures,
            'is_routable'            => $this->isRoutable(),
            'logo_url'               => $this->logo_url,
            'logo_svg'               => $this->logo_svg,
            'website_url'            => $this->website_url,
            'sort_order'             => $this->sort_order ?? 0,
            'is_partner_featured'    => $this->is_partner_featured ?? true,
            'avg_speed_minutes'      => $this->avg_speed_minutes,
            'on_time_rate'           => $this->on_time_rate,
            'accounts'               => $this->whenLoaded('accounts', fn () =>
                $this->accounts->map(fn ($a) => [
                    'id'          => $a->id,
                    'environment' => $a->environment,
                    'status'      => $a->status,
                    // credentials_ref is visible to admin but not the secret itself
                    'credentials_ref' => $a->credentials_ref,
                ])
            ),
            'notes'      => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
