<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\PresentsWalletBalances;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    use PresentsWalletBalances;

    /**
     * Phase 2B-3 (C3): precomputed balance view set by collectionWithViews(); null = compute per wallet.
     *
     * @var array{total_balance:string, reserved_balance:string, available_balance:string}|null
     */
    public ?array $balanceView = null;

    /**
     * Phase 2B-3 (C3): same as collection() (same JSON shape, paginator kept), but the balance views of
     * the whole page come from one WalletBalanceReader::operationalViews() call: one reserved-holds
     * query per page while holds are enabled, none while they are disabled.
     */
    public static function collectionWithViews($resource): AnonymousResourceCollection
    {
        $collection = static::collection($resource);

        $views = app(WalletBalanceReader::class)->operationalViews(
            $collection->collection->map(fn (self $item) => $item->resource)->all()
        );

        $collection->collection->each(function (self $item) use ($views): void {
            $item->balanceView = $views[(int) $item->resource->id] ?? null;
        });

        return $collection;
    }

    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'currency' => $this->currency?->code,
            'currency_id' => $this->currency_id,
            'balance' => $this->balance,
            'frozen_balance' => $this->frozen_balance,
            'pending_balance' => $this->pending_balance,
            'status' => $this->status,
        ];

        // Phase 2B-2 (O5): standardized total/reserved/available decimal strings on every wallet API.
        // Existing keys above keep their meaning and type. total is the operational wallets.balance;
        // reserved is zero (no query) while wallet holds are disabled, so available == balance then.
        return $data + $this->walletBalanceFields((int) $this->id, (int) $this->currency_id, (string) ($this->balance ?? '0'), $this->balanceView);
    }
}
