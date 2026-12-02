<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\WalletTransactionResource;
use App\Models\Wallet;
use App\Models\WalletHold;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FE-M10: Admin endpoints for wallet holds and transactions.
 *
 *   GET /api/v1/admin/wallets/{id}/holds        — paginated wallet holds
 *   GET /api/v1/admin/wallets/{id}/transactions — paginated wallet transactions
 *
 * All amount fields are decimal strings — never floats.
 */
class WalletHoldsController extends Controller
{
    /**
     * GET /api/v1/admin/wallets/{wallet}/holds
     * Paginated wallet_holds for a given wallet.
     * Optionally filter by state query param.
     */
    public function holds(Request $request, Wallet $wallet): JsonResponse
    {
        $query = WalletHold::with(['asset', 'actor'])
            ->where('wallet_id', $wallet->id)
            ->orderByDesc('created_at');

        if ($state = $request->query('state')) {
            $query->where('state', strtoupper($state));
        }

        $paginated = $query->paginate($request->integer('per_page', 20));

        $data = $paginated->through(fn($hold) => [
            'id'              => $hold->id,
            'wallet_id'       => $hold->wallet_id,
            'user_id'         => $hold->user_id,
            'asset_code'      => $hold->asset?->code,
            'amount'          => (string) $hold->amount,
            'settled_amount'  => (string) $hold->settled_amount,
            'purpose'         => $hold->purpose,
            'reference_type'  => $hold->reference_type,
            'reference_id'    => $hold->reference_id,
            'state'           => $hold->state,
            'expires_at'      => $hold->expires_at,
            'settled_at'      => $hold->settled_at,
            'released_at'     => $hold->released_at,
            'released_reason' => $hold->released_reason,
            'actor_id'        => $hold->actor_id,
            'created_at'      => $hold->created_at,
            'updated_at'      => $hold->updated_at,
        ]);

        return response()->json($data);
    }

    /**
     * GET /api/v1/admin/wallets/{wallet}/transactions
     * Paginated wallet_transactions for a given wallet.
     */
    public function transactions(Request $request, Wallet $wallet): JsonResponse
    {
        $query = $wallet->transactions()
            ->orderByDesc('created_at');

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        $paginated = $query->paginate($request->integer('per_page', 20));

        $data = $paginated->through(fn($tx) => [
            'id'             => $tx->id,
            'wallet_id'      => $tx->wallet_id,
            'type'           => $tx->type,
            'amount'         => number_format((float) $tx->amount, 8, '.', ''),
            'balance_after'  => number_format((float) $tx->balance_after, 8, '.', ''),
            'reference_type' => $tx->reference_type,
            'reference_id'   => $tx->reference_id,
            'note'           => $tx->note,
            'created_by'     => $tx->created_by,
            'created_at'     => $tx->created_at,
        ]);

        return response()->json($data);
    }
}
