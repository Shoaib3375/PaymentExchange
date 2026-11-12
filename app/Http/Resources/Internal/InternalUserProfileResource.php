<?php

namespace App\Http\Resources\Internal;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InternalUserProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->id,
            'status'               => $this->status,
            'kyc_status'           => $this->kyc_status,
            'country'              => $this->country,
            'email_verified_at'    => $this->email_verified_at?->toIso8601ZuluString(),
            'two_factor_enabled_at' => $this->two_factor_enabled_at?->toIso8601ZuluString(),
            'account_type'         => $this->account_type ?? null,
            'phone_verified_at'    => isset($this->phone_verified_at)
                ? $this->phone_verified_at?->toIso8601ZuluString()
                : null,
            'created_at'           => $this->created_at?->toIso8601ZuluString(),
            // NEVER include: password, remember_token, two_factor_secret, tokens
        ];
    }
}
