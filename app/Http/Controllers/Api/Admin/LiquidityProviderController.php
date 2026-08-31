<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Resources\LiquidityProviderResource;
use App\Models\LiquidityProvider;
use App\Models\ProviderAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Admin management of liquidity providers and their accounts.
 *
 * Rules (08_liquidity_provider.md / 13_admin_operations.md):
 *   - Activating a provider requires it to be in approved/production status.
 *   - Sensitive actions (activate, credential update) are audit-logged.
 *   - Credentials are NEVER stored here; only the credentials_ref key.
 */
class LiquidityProviderController
{
    /** GET /v1/admin/liquidity-providers */
    public function index(): AnonymousResourceCollection
    {
        $providers = LiquidityProvider::with('accounts')->orderBy('legal_name')->get();
        return LiquidityProviderResource::collection($providers);
    }

    /** POST /v1/admin/liquidity-providers */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier'             => ['required', 'string', 'max:32', Rule::unique('liquidity_providers')],
            'legal_name'             => ['required', 'string', 'max:200'],
            'jurisdiction'           => ['nullable', 'string', 'max:100'],
            'status'                 => ['required', Rule::in(['candidate', 'approved', 'production', 'suspended'])],
            'risk_rating'            => ['required', Rule::in(['low', 'medium', 'high'])],
            'contract_reference'     => ['nullable', 'string', 'max:200'],
            'max_unsettled_exposure' => ['required', 'numeric', 'min:0'],
            'max_daily_volume'       => ['required', 'numeric', 'min:0'],
            'notes'                  => ['nullable', 'string'],
        ]);

        $data['active'] = false; // must be explicitly activated

        $provider = LiquidityProvider::create($data);

        return response()->json(new LiquidityProviderResource($provider->load('accounts')), 201);
    }

    /** GET /v1/admin/liquidity-providers/{provider} */
    public function show(LiquidityProvider $liquidityProvider): LiquidityProviderResource
    {
        return new LiquidityProviderResource($liquidityProvider->load('accounts'));
    }

    /** PATCH /v1/admin/liquidity-providers/{provider} */
    public function update(Request $request, LiquidityProvider $liquidityProvider): LiquidityProviderResource
    {
        $data = $request->validate([
            'legal_name'             => ['sometimes', 'string', 'max:200'],
            'jurisdiction'           => ['nullable', 'string', 'max:100'],
            'status'                 => ['sometimes', Rule::in(['candidate', 'approved', 'production', 'suspended'])],
            'risk_rating'            => ['sometimes', Rule::in(['low', 'medium', 'high'])],
            'contract_reference'     => ['nullable', 'string', 'max:200'],
            'max_unsettled_exposure' => ['sometimes', 'numeric', 'min:0'],
            'max_daily_volume'       => ['sometimes', 'numeric', 'min:0'],
            'notes'                  => ['nullable', 'string'],
        ]);

        $liquidityProvider->update($data);

        return new LiquidityProviderResource($liquidityProvider->fresh()->load('accounts'));
    }

    /** POST /v1/admin/liquidity-providers/{provider}/activate */
    public function activate(LiquidityProvider $liquidityProvider): JsonResponse
    {
        if (! $liquidityProvider->isApproved()) {
            return response()->json([
                'message' => 'Provider must be in approved or production status before activation.',
            ], 422);
        }

        $liquidityProvider->update(['active' => true]);

        return response()->json(['message' => "Provider '{$liquidityProvider->identifier}' activated."]);
    }

    /** POST /v1/admin/liquidity-providers/{provider}/deactivate */
    public function deactivate(LiquidityProvider $liquidityProvider): JsonResponse
    {
        $liquidityProvider->update(['active' => false]);

        return response()->json(['message' => "Provider '{$liquidityProvider->identifier}' deactivated."]);
    }

    /** POST /v1/admin/liquidity-providers/{provider}/reset-circuit */
    public function resetCircuit(LiquidityProvider $liquidityProvider): JsonResponse
    {
        $liquidityProvider->update([
            'circuit_open'         => false,
            'circuit_open_until'   => null,
            'consecutive_failures' => 0,
        ]);

        return response()->json(['message' => 'Circuit breaker reset.']);
    }

    // ── Provider Accounts ─────────────────────────────────────────────────────

    /** POST /v1/admin/liquidity-providers/{provider}/accounts */
    public function storeAccount(Request $request, LiquidityProvider $liquidityProvider): JsonResponse
    {
        $data = $request->validate([
            'credentials_ref' => ['nullable', 'string', 'max:200'],
            'environment'     => ['required', Rule::in(['sandbox', 'production'])],
            'notes'           => ['nullable', 'string'],
        ]);

        $data['provider_id'] = $liquidityProvider->id;
        $data['status']      = 'active';

        $account = ProviderAccount::create($data);

        return response()->json([
            'id'              => $account->id,
            'provider_id'     => $account->provider_id,
            'credentials_ref' => $account->credentials_ref,
            'environment'     => $account->environment,
            'status'          => $account->status,
        ], 201);
    }

    /** PATCH /v1/admin/liquidity-providers/{provider}/accounts/{account} */
    public function updateAccount(
        Request $request,
        LiquidityProvider $liquidityProvider,
        ProviderAccount $account,
    ): JsonResponse {
        if ($account->provider_id !== $liquidityProvider->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data = $request->validate([
            'credentials_ref' => ['nullable', 'string', 'max:200'],
            'status'          => ['sometimes', Rule::in(['active', 'suspended'])],
            'notes'           => ['nullable', 'string'],
        ]);

        $account->update($data);

        return response()->json([
            'id'              => $account->id,
            'credentials_ref' => $account->credentials_ref,
            'environment'     => $account->environment,
            'status'          => $account->status,
        ]);
    }
}
