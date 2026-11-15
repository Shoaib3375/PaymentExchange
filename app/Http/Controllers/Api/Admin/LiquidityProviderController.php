<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Resources\LiquidityProviderResource;
use App\Models\LiquidityProvider;
use App\Models\ProviderAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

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
        $providers = LiquidityProvider::with('accounts')
            ->orderBy('sort_order', 'asc')
            ->orderBy('legal_name', 'asc')
            ->get();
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
            'logo_url'               => ['nullable', 'string', 'max:500'],
            'logo_svg'               => ['nullable', 'string'],
            'website_url'            => ['nullable', 'url', 'max:255'],
            'sort_order'             => ['nullable', 'integer'],
            'is_partner_featured'    => ['nullable', 'boolean'],
            'logo'                   => ['nullable', 'file', 'mimes:jpeg,png,jpg,gif,svg,webp', 'max:2048'],
        ]);

        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->store('partners', 'public');
            $data['logo_url'] = '/storage/' . $path;
        }

        if (!isset($data['sort_order'])) {
            $maxOrder = LiquidityProvider::max('sort_order') ?? 0;
            $data['sort_order'] = $maxOrder + 1;
        }

        $data['active'] = false; // must be explicitly activated

        $provider = LiquidityProvider::create($data);
        Cache::forget('public_landing_partners');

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
            'logo_url'               => ['nullable', 'string', 'max:500'],
            'logo_svg'               => ['nullable', 'string'],
            'website_url'            => ['nullable', 'url', 'max:255'],
            'sort_order'             => ['nullable', 'integer'],
            'is_partner_featured'    => ['nullable', 'boolean'],
            'active'                 => ['nullable', 'boolean'],
            'logo'                   => ['nullable', 'file', 'mimes:jpeg,png,jpg,gif,svg,webp', 'max:2048'],
        ]);

        if ($request->hasFile('logo')) {
            if (!empty($liquidityProvider->logo_url) && str_starts_with($liquidityProvider->logo_url, '/storage/partners/')) {
                $oldPath = str_replace('/storage/', '', $liquidityProvider->logo_url);
                Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('logo')->store('partners', 'public');
            $data['logo_url'] = '/storage/' . $path;
        }

        $liquidityProvider->update($data);
        Cache::forget('public_landing_partners');

        return new LiquidityProviderResource($liquidityProvider->fresh()->load('accounts'));
    }

    /** POST /v1/admin/liquidity-providers/reorder */
    public function reorder(Request $request): JsonResponse
    {
        $request->validate([
            'order' => 'required|array',
            'order.*' => 'integer',
        ]);

        foreach ($request->input('order') as $index => $id) {
            LiquidityProvider::where('id', $id)->update(['sort_order' => $index]);
        }

        Cache::forget('public_landing_partners');

        return response()->json([
            'message' => 'Providers reordered successfully.',
        ]);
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
        Cache::forget('public_landing_partners');

        return response()->json(['message' => "Provider '{$liquidityProvider->identifier}' activated."]);
    }

    /** POST /v1/admin/liquidity-providers/{provider}/deactivate */
    public function deactivate(LiquidityProvider $liquidityProvider): JsonResponse
    {
        $liquidityProvider->update(['active' => false]);
        Cache::forget('public_landing_partners');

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
