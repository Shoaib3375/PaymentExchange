<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\Fintech\InsufficientAvailableBalanceException;
use App\Http\Controllers\Controller;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class WalletController extends Controller
{
    public function __construct(private WalletLedgerService $ledger) {}

    public function index(Request $request): JsonResponse
    {
        $query = Wallet::with(['user', 'currency']);

        if ($userId = $request->query('user_id')) {
            $query->where('user_id', $userId);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $wallets = $query->orderByDesc('updated_at')->paginate($request->integer('per_page', 20));

        return response()->json(WalletResource::collection($wallets)->response()->getData(true));
    }

    public function show(Wallet $wallet): JsonResponse
    {
        $wallet->load(['user', 'currency']);
        $transactions = $wallet->transactions()->orderByDesc('created_at')->limit(100)->get();

        return response()->json([
            'wallet' => new WalletResource($wallet),
            'transactions' => WalletTransactionResource::collection($transactions),
        ]);
    }

    public function freeze(Wallet $wallet): JsonResponse
    {
        $this->ledger->freeze($wallet);

        return response()->json(['data' => new WalletResource($wallet->fresh()->load('currency'))]);
    }

    public function unfreeze(Wallet $wallet): JsonResponse
    {
        $this->ledger->unfreeze($wallet);

        return response()->json(['data' => new WalletResource($wallet->fresh()->load('currency'))]);
    }

    public function adjust(Request $request, Wallet $wallet): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'not_in:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        // FE-M09b shadow gate: when governance is enforced, manual wallet adjustments
        // require a pre-approved MANUAL_WALLET_ADJUSTMENT maker-checker request.
        if (config('fintech.governance.enforce')) {
            $approved = ApprovalRequest::where('status', 'APPROVED')
                ->where('operation_type', 'MANUAL_WALLET_ADJUSTMENT')
                ->where('payload->wallet_id', (string) $wallet->id)
                ->exists();
            if (!$approved) {
                return response()->json(['message' => 'Governance approval required for manual wallet adjustments'], 403);
            }
        }

        try {
            $tx = $this->ledger->adjust($wallet, (string) $data['amount'], $request->user()->id, $data['note'] ?? null);
        } catch (InsufficientAvailableBalanceException $e) {
            // Phase 2B-2 (O2): a negative adjustment may not spend reserved funds. No override in this phase.
            return response()->json(['message' => $e->getMessage(), 'code' => InsufficientAvailableBalanceException::CODE], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        activity()->performedOn($wallet)->causedBy($request->user())
            ->withProperties(['amount' => $data['amount'], 'note' => $data['note'] ?? null])
            ->log('Wallet adjusted');

        return response()->json([
            'wallet' => new WalletResource($wallet->fresh()->load('currency')),
            'transaction' => new WalletTransactionResource($tx),
        ]);
    }

    public function userWallets(User $user): JsonResponse
    {
        $wallets = $user->wallets()->with('currency')->get();

        return response()->json(['data' => WalletResource::collection($wallets)]);
    }
}
