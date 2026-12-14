<?php

declare(strict_types=1);

namespace App\Http\Resources\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\PrivateSendCopy;
use App\Domain\PrivateSend\PrivateSendMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PrivateSendQuote $resource
 */
class QuoteResource extends JsonResource
{
    public function __construct(PrivateSendQuote $quote, private readonly ?string $accessToken = null)
    {
        parent::__construct($quote);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $q = $this->resource;
        $data = [
            'id' => $q->uuid,
            'asset' => $q->asset_code,
            'network' => $q->network_code,
            'receive_amount' => PrivateSendMoney::display((string) $q->receive_amount),
            'deposit_amount' => PrivateSendMoney::display((string) $q->deposit_amount),
            'fee' => [
                'amount' => PrivateSendMoney::difference((string) $q->deposit_amount, (string) $q->receive_amount),
                'percent' => (string) $q->fee_percent,
                'level' => $q->fee_level,
                'warn_threshold_percent' => (string) config('private_send.quote.fee_warn_percent', '5'),
                'block_threshold_percent' => (string) config('private_send.quote.fee_block_percent', '15'),
            ],
            'expires_at' => $q->expires_at->toIso8601String(),
            'expires_in_seconds' => max(0, (int) now()->diffInSeconds($q->expires_at, false)),
            'provider_warning' => $q->warning_message,
            'notice' => PrivateSendCopy::NOTICE,
        ];
        if ($this->accessToken !== null) {
            $data['access_token'] = $this->accessToken;
        }

        return $data;
    }
}
