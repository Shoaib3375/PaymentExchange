<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DepositRequest;
use App\Models\Wallet;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DepositRequestController extends Controller
{
    public function __construct(
        private WalletLedgerService $walletService
    ) {}

    /**
     * Lock the request row (must run inside a transaction) and load its current
     * state into the route-bound instance, so status checks see committed data.
     */
    private function lockAndRefresh(DepositRequest $depositRequest): void
    {
        $locked = DepositRequest::whereKey($depositRequest->getKey())->lockForUpdate()->firstOrFail();
        $depositRequest->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Get all deposit requests with filtering
     */
    public function index(Request $request): JsonResponse
    {
        $query = DepositRequest::with([
            'user:id,name,email',
            'currency:id,code,name,symbol',
            'walletAddress:id,address,label',
            'confirmedBy:id,name'
        ]);

        // Filter by status
        if ($request->status) {
            $query->where('status', $request->status);
        }

        // Filter by currency
        if ($request->currency_id) {
            $query->where('currency_id', $request->currency_id);
        }

        // Filter by date range
        if ($request->from_date) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->to_date) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        // Search by reference or user email
        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('reference', 'like', '%' . $request->search . '%')
                  ->orWhereHas('user', function ($userQuery) use ($request) {
                      $userQuery->where('email', 'like', '%' . $request->search . '%')
                                ->orWhere('name', 'like', '%' . $request->search . '%');
                  });
            });
        }

        $deposits = $query->orderBy('created_at', 'desc')->paginate(20);

        return response()->json([
            'success' => true,
            'deposits' => $deposits
        ]);
    }

    /**
     * Get deposit request details
     */
    public function show(DepositRequest $depositRequest): JsonResponse
    {
        $depositRequest->load([
            'user:id,name,email',
            'currency:id,code,name,symbol',
            'walletAddress:id,address,label,extra_fields',
            'confirmedBy:id,name'
        ]);

        return response()->json([
            'success' => true,
            'deposit' => $depositRequest
        ]);
    }

    /**
     * Confirm deposit request
     */
    public function confirm(DepositRequest $depositRequest, Request $request): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        DB::transaction(function () use ($depositRequest, $request) {
            // Request row first, wallet row second; status re-checked on the locked row.
            $this->lockAndRefresh($depositRequest);

            if ($depositRequest->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => 'Only pending deposits can be confirmed'
                ]);
            }

            // Get or create wallet for user
            $wallet = Wallet::firstOrCreate([
                'user_id' => $depositRequest->user_id,
                'currency_id' => $depositRequest->currency_id,
            ], [
                'balance' => 0,
                'frozen_balance' => 0,
                'pending_balance' => 0,
                'status' => 'active'
            ]);

            // Credit the wallet
            $this->walletService->credit(
                wallet: $wallet,
                amount: (string) $depositRequest->amount,
                type: 'deposit',
                refType: 'deposit_request',
                refId: $depositRequest->id,
                note: "Deposit confirmed: {$depositRequest->reference}",
                createdBy: auth()->id()
            );

            // Update deposit request
            $depositRequest->update([
                'status' => 'confirmed',
                'admin_notes' => $request->admin_notes,
                'confirmed_by' => auth()->id(),
                'confirmed_at' => now()
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Deposit confirmed successfully',
            'deposit' => $depositRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * Reject deposit request
     */
    public function reject(DepositRequest $depositRequest, Request $request): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'required|string|max:1000'
        ]);

        DB::transaction(function () use ($depositRequest, $request) {
            $this->lockAndRefresh($depositRequest);

            if ($depositRequest->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => 'Only pending deposits can be rejected'
                ]);
            }

            $depositRequest->update([
                'status' => 'rejected',
                'admin_notes' => $request->admin_notes,
                'confirmed_by' => auth()->id(),
                'confirmed_at' => now()
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Deposit rejected successfully',
            'deposit' => $depositRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * Bulk operations on deposit requests
     */
    public function bulkAction(Request $request): JsonResponse
    {
        $request->validate([
            'action' => 'required|in:confirm,reject',
            'deposit_ids' => 'required|array|min:1',
            'deposit_ids.*' => 'exists:deposit_requests,id',
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        $deposits = DepositRequest::whereIn('id', $request->deposit_ids)
            ->where('status', 'pending')
            ->get();

        if ($deposits->count() !== count($request->deposit_ids)) {
            throw ValidationException::withMessages([
                'deposit_ids' => 'Some deposits are not pending or do not exist'
            ]);
        }

        $processed = 0;

        DB::transaction(function () use ($deposits, $request, &$processed) {
            foreach ($deposits as $deposit) {
                $this->lockAndRefresh($deposit);

                // Already actioned by a concurrent request: skip, never apply twice.
                if ($deposit->status !== 'pending') {
                    continue;
                }

                if ($request->action === 'confirm') {
                    // Get or create wallet for user
                    $wallet = Wallet::firstOrCreate([
                        'user_id' => $deposit->user_id,
                        'currency_id' => $deposit->currency_id,
                    ], [
                        'balance' => 0,
                        'frozen_balance' => 0,
                        'pending_balance' => 0,
                        'status' => 'active'
                    ]);

                    // Credit the wallet
                    $this->walletService->credit(
                        wallet: $wallet,
                        amount: (string) $deposit->amount,
                        type: 'deposit',
                        refType: 'deposit_request',
                        refId: $deposit->id,
                        note: "Bulk deposit confirmed: {$deposit->reference}",
                        createdBy: auth()->id()
                    );
                }

                // Update deposit request
                $deposit->update([
                    'status' => $request->action === 'confirm' ? 'confirmed' : 'rejected',
                    'admin_notes' => $request->admin_notes,
                    'confirmed_by' => auth()->id(),
                    'confirmed_at' => now()
                ]);

                $processed++;
            }
        });

        return response()->json([
            'success' => true,
            'message' => "Successfully {$request->action}ed {$processed} deposits",
            'processed_count' => $processed
        ]);
    }

    /**
     * Get deposit statistics
     */
    public function statistics(): JsonResponse
    {
        $stats = [
            'total_pending' => DepositRequest::where('status', 'pending')->count(),
            'total_confirmed' => DepositRequest::where('status', 'confirmed')->count(),
            'total_rejected' => DepositRequest::where('status', 'rejected')->count(),
            'today_deposits' => DepositRequest::whereDate('created_at', today())->count(),
            'pending_amount' => DepositRequest::where('status', 'pending')->sum('amount'),
            'confirmed_amount' => DepositRequest::where('status', 'confirmed')->sum('amount'),
        ];

        return response()->json([
            'success' => true,
            'statistics' => $stats
        ]);
    }
}
