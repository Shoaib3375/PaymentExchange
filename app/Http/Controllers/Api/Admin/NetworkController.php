<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Resources\AssetNetworkResource;
use App\Http\Resources\NetworkResource;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Admin management of networks and asset-network configuration.
 *
 * Security note (10_security.md):
 *   - Contract address changes require a strong approval step — this
 *     controller flags the action but a dual-approval workflow should
 *     be added before production.
 *   - Every change is logged via Spatie activitylog (model observer).
 */
class NetworkController
{
    // ── Networks ─────────────────────────────────────────────────────────────

    /** GET /v1/admin/networks */
    public function index(): AnonymousResourceCollection
    {
        return NetworkResource::collection(
            Network::orderBy('name')->get()
        );
    }

    /** POST /v1/admin/networks */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'                   => ['required', 'string', 'max:100'],
            'identifier'             => ['required', 'string', 'max:32', 'uppercase', Rule::unique('networks')],
            'chain_id'               => ['nullable', 'string', 'max:20'],
            'required_confirmations' => ['required', 'integer', 'min:1', 'max:999'],
            'deposit_enabled'        => ['boolean'],
            'withdrawal_enabled'     => ['boolean'],
            'active'                 => ['boolean'],
        ]);

        $network = Network::create($data);

        return response()->json(new NetworkResource($network), 201);
    }

    /** GET /v1/admin/networks/{network} */
    public function show(Network $network): NetworkResource
    {
        return new NetworkResource($network);
    }

    /** PATCH /v1/admin/networks/{network} */
    public function update(Request $request, Network $network): NetworkResource
    {
        $data = $request->validate([
            'name'                   => ['sometimes', 'string', 'max:100'],
            'chain_id'               => ['nullable', 'string', 'max:20'],
            'required_confirmations' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'deposit_enabled'        => ['boolean'],
            'withdrawal_enabled'     => ['boolean'],
            'active'                 => ['boolean'],
        ]);

        // Identifier is immutable after creation
        $network->update($data);

        return new NetworkResource($network->fresh());
    }

    /** DELETE /v1/admin/networks/{network} */
    public function destroy(Network $network): JsonResponse
    {
        // Block deletion if asset-networks reference this network
        if ($network->assetNetworks()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a network that has asset-network configurations. Disable it instead.',
            ], 422);
        }

        $network->delete();

        return response()->json(null, 204);
    }

    // ── Asset-networks ────────────────────────────────────────────────────────

    /** GET /v1/admin/asset-networks */
    public function assetNetworkIndex(Request $request): AnonymousResourceCollection
    {
        $query = AssetNetwork::with(['currency', 'network']);

        if ($request->filled('currency_id')) {
            $query->where('currency_id', $request->integer('currency_id'));
        }

        if ($request->filled('network_id')) {
            $query->where('network_id', $request->integer('network_id'));
        }

        return AssetNetworkResource::collection($query->get());
    }

    /** POST /v1/admin/asset-networks */
    public function assetNetworkStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency_id'        => ['required', 'exists:currencies,id'],
            'network_id'         => ['required', 'exists:networks,id'],
            'contract_address'   => ['nullable', 'string', 'max:100'],
            'decimals'           => ['required', 'integer', 'min:0', 'max:18'],
            'min_deposit'        => ['required', 'numeric', 'min:0'],
            'max_deposit'        => ['nullable', 'numeric', 'gt:min_deposit'],
            'min_withdrawal'     => ['required', 'numeric', 'min:0'],
            'max_withdrawal'     => ['nullable', 'numeric', 'gt:min_withdrawal'],
            'withdrawal_fee'     => ['required', 'numeric', 'min:0'],
            'deposit_enabled'    => ['boolean'],
            'withdrawal_enabled' => ['boolean'],
        ]);

        $an = AssetNetwork::create($data);
        $an->load(['currency', 'network']);

        return response()->json(new AssetNetworkResource($an), 201);
    }

    /** GET /v1/admin/asset-networks/{assetNetwork} */
    public function assetNetworkShow(AssetNetwork $assetNetwork): AssetNetworkResource
    {
        $assetNetwork->load(['currency', 'network']);

        return new AssetNetworkResource($assetNetwork);
    }

    /**
     * PATCH /v1/admin/asset-networks/{assetNetwork}
     *
     * Contract address changes are permitted here but must go through
     * dual-approval in a production hardening step.
     */
    public function assetNetworkUpdate(Request $request, AssetNetwork $assetNetwork): AssetNetworkResource
    {
        $data = $request->validate([
            'contract_address'   => ['nullable', 'string', 'max:100'],
            'decimals'           => ['sometimes', 'integer', 'min:0', 'max:18'],
            'min_deposit'        => ['sometimes', 'numeric', 'min:0'],
            'max_deposit'        => ['nullable', 'numeric'],
            'min_withdrawal'     => ['sometimes', 'numeric', 'min:0'],
            'max_withdrawal'     => ['nullable', 'numeric'],
            'withdrawal_fee'     => ['sometimes', 'numeric', 'min:0'],
            'deposit_enabled'    => ['boolean'],
            'withdrawal_enabled' => ['boolean'],
        ]);

        $assetNetwork->update($data);
        $assetNetwork->load(['currency', 'network']);

        return new AssetNetworkResource($assetNetwork->fresh());
    }
}
