<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'country' => $this->country,
            'address' => $this->address,
            'avatar_path' => $this->avatar_path,
            'status' => $this->status,
            'kyc_status' => $this->kyc_status,
            'is_admin' => $this->is_admin,
            'two_factor_enabled' => $this->two_factor_enabled_at !== null,
            'referral_code' => $this->referral_code,
            'referral_link' => $this->referral_link,
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            // Swap order stats — available when loaded with withCount/withSum
            'exchange_count'    => $this->exchange_requests_count ?? $this->exchangeRequests()->count(),
            'orders_count'      => $this->orders_count ?? 0,
            'orders_volume_usd' => $this->orders_volume_usd ?? '0',
        ];
    }
}
