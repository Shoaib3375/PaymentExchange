<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\AssetNetworkResource;
use App\Http\Resources\NetworkResource;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Public-facing network controller.
 *
 * Exposes supported networks and asset-network combinations so the
 * frontend can present the user with valid choices when requesting a quote.
 */
class NetworkController
{
    /**
     * List all active networks.
     * Optionally filter by deposit_enabled or withdrawal_enabled.
     *
     * GET /v1/networks
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Network::query()->where('active', true);

        if ($request->boolean('deposit_enabled')) {
            $query->where('deposit_enabled', true);
        }

        if ($request->boolean('withdrawal_enabled')) {
            $query->where('withdrawal_enabled', true);
        }

        return NetworkResource::collection($query->orderBy('name')->get());
    }

    /**
     * List asset-network combinations available for a given currency.
     * Only returns combinations where both the network and the asset are enabled.
     *
     * GET /v1/currencies/{currency}/networks
     */
    public function forCurrency(Currency $currency): AnonymousResourceCollection
    {
        $assetNetworks = AssetNetwork::query()
            ->where('currency_id', $currency->id)
            ->with('network')
            ->whereHas('network', fn ($q) => $q->where('active', true))
            ->get();

        return AssetNetworkResource::collection($assetNetworks);
    }

    /**
     * Return which networks are supported for a given asset pair.
     * Used by the quote flow: the customer must select a network before
     * requesting a quote (from 03_exchange_flows.md).
     *
     * GET /v1/pairs/{sellAsset}/{buyAsset}/networks
     */
    public function forPair(string $sellAsset, string $buyAsset): JsonResponse
    {
        $sell = Currency::where('code', strtoupper($sellAsset))->where('status', 'active')->first();
        $buy  = Currency::where('code', strtoupper($buyAsset))->where('status', 'active')->first();

        if (! $sell || ! $buy) {
            return response()->json(['message' => 'One or more assets are not supported.'], 422);
        }

        $sellNetworks = AssetNetwork::where('currency_id', $sell->id)
            ->where('deposit_enabled', true)
            ->with('network')
            ->whereHas('network', fn ($q) => $q->where('active', true)->where('deposit_enabled', true))
            ->get();

        $buyNetworks = AssetNetwork::where('currency_id', $buy->id)
            ->where('withdrawal_enabled', true)
            ->with('network')
            ->whereHas('network', fn ($q) => $q->where('active', true)->where('withdrawal_enabled', true))
            ->get();

        return response()->json([
            'sell_asset'   => $sell->code,
            'buy_asset'    => $buy->code,
            'sell_networks' => AssetNetworkResource::collection($sellNetworks),
            'buy_networks'  => AssetNetworkResource::collection($buyNetworks),
        ]);
    }
}
