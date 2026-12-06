<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\OutboxEvent;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Services\OutboxEventFactory;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WithdrawRequestController extends Controller
{
    public function __construct(
        private WalletLedgerService $walletService
    ) {}

    /**
     * Lock the request row (must run inside a transaction) and load its current
     * state into the route-bound instance, so status checks see committed data.
     */
    private function lockAndRefresh(WithdrawRequest $withdrawRequest): void
    {
        $locked = WithdrawRequest::whereKey($withdrawRequest->getKey())->lockForUpdate()->firstOrFail();
        $withdrawRequest->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Get all withdrawal requests with filtering
     */
    public function index(Request $request): JsonResponse
    {
        $query = WithdrawRequest::with([
            'user:id,name,email',
            'currency:id,code,name,symbol',
            'approvedBy:id,name',
            'processedBy:id,name'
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

        $withdrawals = $query->orderBy('created_at', 'desc')->paginate(20);

        return response()->json([
            'success' => true,
            'withdrawals' => $withdrawals
        ]);
    }

    /**
     * Get withdrawal request details
     */
    public function show(WithdrawRequest $withdrawRequest): JsonResponse
    {
        $withdrawRequest->load([
            'user:id,name,email',
            'currency:id,code,name,symbol',
            'approvedBy:id,name',
            'processedBy:id,name'
        ]);

        return response()->json([
            'success' => true,
            'withdrawal' => $withdrawRequest
        ]);
    }

    /**
     * Approve withdrawal request (freezes user funds)
     */
    public function approve(WithdrawRequest $withdrawRequest, Request $request): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        // Everything below runs in ONE transaction. Lock order (same as reject/complete/bulk):
        // withdraw_requests row first, then the wallets row (WalletLedgerService::debit re-locks
        // the same wallet row, which this transaction already holds). The status re-check, the
        // governance gate lookup and the ownership/amount revalidation all happen AFTER the lock.
        $outcome = DB::transaction(function () use ($withdrawRequest, $request) {
            $this->lockAndRefresh($withdrawRequest);

            // Idempotent repeat/concurrent approve: no second debit, outbox event or audit trail.
            if ($withdrawRequest->status === 'approved') {
                return 'already_approved';
            }

            if ($withdrawRequest->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => 'Only pending withdrawals can be approved'
                ]);
            }

            // FE-M09b shadow gate (evaluated under the lock): when governance is enforced and the
            // amount exceeds the threshold, require a pre-approved LARGE_WITHDRAWAL maker-checker
            // request bound to this withdrawal id, user and amount.
            $approvalUserId = null;
            if (config('fintech.governance.enforce') && bccomp((string) $withdrawRequest->amount, (string) config('fintech.governance.large_withdrawal_threshold', 10000), 8) > 0) {
                $matched = ApprovalRequest::where('status', 'APPROVED')
                    ->where('operation_type', 'LARGE_WITHDRAWAL')
                    ->whereRaw("payload->>'withdrawal_id' = ?", [(string) $withdrawRequest->id])
                    ->get()
                    ->first(fn (ApprovalRequest $a) => $this->approvalMatchesWithdrawal($a, $withdrawRequest));
                if ($matched === null) {
                    return 'governance_denied';
                }
                $approvalUserId = ((array) $matched->payload)['user_id'];
            }

            // Get user's wallet
            $wallet = Wallet::where('user_id', $withdrawRequest->user_id)
                ->where('currency_id', $withdrawRequest->currency_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Revalidate ownership on the locked wallet row via the centralized policy
            // (withdrawal owner/currency, locked wallet, approval payload user, ledger history).
            if (Gate::forUser($request->user())->denies('bindWallet', [$withdrawRequest, $wallet, $approvalUserId])) {
                return 'ownership_denied';
            }

            // Revalidate amount on the locked row.
            if (! preg_match('/^\d+(\.\d+)?$/', (string) $withdrawRequest->amount) || bccomp((string) $withdrawRequest->amount, '0', 8) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Withdrawal amount is invalid'
                ]);
            }

            // Check if user still has sufficient balance
            if (bccomp($withdrawRequest->amount, $wallet->balance, 8) > 0) {
                throw ValidationException::withMessages([
                    'amount' => 'User has insufficient balance for this withdrawal'
                ]);
            }

            // Debit the wallet amount (this will reduce available balance)
            $this->walletService->debit(
                wallet: $wallet,
                amount: (string) $withdrawRequest->amount,
                type: 'withdrawal',
                refType: 'withdraw_request',
                refId: $withdrawRequest->id,
                note: "Withdrawal approved: {$withdrawRequest->reference}",
                createdBy: auth()->id()
            );

            // Update withdrawal request
            $withdrawRequest->update([
                'status' => 'approved',
                'admin_notes' => $request->admin_notes,
                'approved_by' => auth()->id(),
                'approved_at' => now()
            ]);

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'withdrawal.approved',
                'payload'    => OutboxEventFactory::withdrawalApproved(
                    $withdrawRequest, auth()->id()
                ),
            ]);

            return 'approved';
        });

        if ($outcome === 'governance_denied') {
            return response()->json(['message' => 'Governance approval required for large withdrawals'], 403);
        }

        if ($outcome === 'ownership_denied') {
            return response()->json(['message' => 'Wallet ownership verification failed for this withdrawal'], 403);
        }
        if ($outcome === 'already_approved') {
            return response()->json([
                'success' => true,
                'already_approved' => true,
                'message' => 'Withdrawal was already approved. No further action taken.',
                'withdrawal' => $withdrawRequest->load(['user:id,name,email', 'currency:id,code,name'])
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Withdrawal approved successfully. Funds have been debited from user wallet.',
            'withdrawal' => $withdrawRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * An APPROVED request satisfies the gate only if it carries all three binding fields
     * (withdrawal_id, user_id, amount) and every one matches this withdrawal. Reference-only
     * payloads no longer pass. withdrawal_reference is optional metadata; if present it
     * must still match.
     */
    private function approvalMatchesWithdrawal(ApprovalRequest $approval, WithdrawRequest $withdrawRequest): bool
    {
        $payload = (array) $approval->payload;

        foreach (['withdrawal_id', 'user_id', 'amount'] as $field) {
            if (! array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                return false;
            }
        }

        if ((string) $payload['withdrawal_id'] !== (string) $withdrawRequest->id) {
            return false;
        }

        if ((string) $payload['user_id'] !== (string) $withdrawRequest->user_id) {
            return false;
        }

        if (! preg_match('/^\d+(\.\d+)?$/', (string) $payload['amount']) || bccomp((string) $payload['amount'], (string) $withdrawRequest->amount, 8) !== 0) {
            return false;
        }

        if (isset($payload['withdrawal_reference']) && (string) $payload['withdrawal_reference'] !== (string) $withdrawRequest->reference) {
            return false;
        }

        return true;
    }

    /**
     * Mark withdrawal as processing (admin is sending funds)
     */
    public function markProcessing(WithdrawRequest $withdrawRequest, Request $request): JsonResponse
    {
        $request->validate([
            'transaction_hash' => 'nullable|string|max:255',
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        DB::transaction(function () use ($withdrawRequest, $request) {
            $this->lockAndRefresh($withdrawRequest);

            if ($withdrawRequest->status !== 'approved') {
                throw ValidationException::withMessages([
                    'status' => 'Only approved withdrawals can be marked as processing'
                ]);
            }

            $withdrawRequest->update([
                'status' => 'processing',
                'transaction_hash' => $request->transaction_hash,
                'admin_notes' => $request->admin_notes ? 
                    ($withdrawRequest->admin_notes . "\n\n" . $request->admin_notes) : 
                    $withdrawRequest->admin_notes,
                'processed_by' => auth()->id(),
                'processed_at' => now()
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Withdrawal marked as processing',
            'withdrawal' => $withdrawRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * Complete withdrawal request
     */
    public function complete(WithdrawRequest $withdrawRequest, Request $request): JsonResponse
    {
        $request->validate([
            'transaction_hash' => 'required|string|max:255',
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        DB::transaction(function () use ($withdrawRequest, $request) {
            $this->lockAndRefresh($withdrawRequest);

            if (!in_array($withdrawRequest->status, ['approved', 'processing'])) {
                throw ValidationException::withMessages([
                    'status' => 'Only approved or processing withdrawals can be completed'
                ]);
            }

            $withdrawRequest->update([
                'status' => 'completed',
                'transaction_hash' => $request->transaction_hash,
                'admin_notes' => $request->admin_notes ? 
                    ($withdrawRequest->admin_notes . "\n\n" . $request->admin_notes) : 
                    $withdrawRequest->admin_notes,
                'processed_by' => auth()->id(),
                'processed_at' => now()
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Withdrawal completed successfully',
            'withdrawal' => $withdrawRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * Reject withdrawal request (refunds user if already approved)
     */
    public function reject(WithdrawRequest $withdrawRequest, Request $request): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'required|string|max:1000'
        ]);

        DB::transaction(function () use ($withdrawRequest, $request) {
            $this->lockAndRefresh($withdrawRequest);

            if (in_array($withdrawRequest->status, ['completed', 'rejected'])) {
                throw ValidationException::withMessages([
                    'status' => 'Completed or already rejected withdrawals cannot be rejected'
                ]);
            }

            // If withdrawal was approved, refund the user
            if (in_array($withdrawRequest->status, ['approved', 'processing'])) {
                $wallet = Wallet::where('user_id', $withdrawRequest->user_id)
                    ->where('currency_id', $withdrawRequest->currency_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Credit back the withdrawal amount
                $this->walletService->credit(
                    wallet: $wallet,
                    amount: (string) $withdrawRequest->amount,
                    type: 'adjustment',
                    refType: 'withdraw_request_refund',
                    refId: $withdrawRequest->id,
                    note: "Withdrawal rejected - refund: {$withdrawRequest->reference}",
                    createdBy: auth()->id()
                );
            }

            // Update withdrawal request
            $withdrawRequest->update([
                'status' => 'rejected',
                'admin_notes' => $request->admin_notes,
                'rejected_by' => auth()->id(),
                'rejected_at' => now(),
            ]);

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'withdrawal.rejected',
                'payload'    => OutboxEventFactory::withdrawalRejected(
                    $withdrawRequest, $request->admin_notes
                ),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Withdrawal rejected successfully' . 
                        ($withdrawRequest->status === 'approved' ? '. Funds have been refunded to user.' : ''),
            'withdrawal' => $withdrawRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * Bulk operations on withdrawal requests
     */
    public function bulkAction(Request $request): JsonResponse
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
            'withdrawal_ids' => 'required|array|min:1',
            'withdrawal_ids.*' => 'exists:withdraw_requests,id',
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        $withdrawals = WithdrawRequest::whereIn('id', $request->withdrawal_ids)
            ->where('status', 'pending')
            ->get();

        if ($withdrawals->count() !== count($request->withdrawal_ids)) {
            throw ValidationException::withMessages([
                'withdrawal_ids' => 'Some withdrawals are not pending or do not exist'
            ]);
        }

        $processed = 0;
        $errors = [];

        DB::transaction(function () use ($withdrawals, $request, &$processed, &$errors) {
            foreach ($withdrawals as $withdrawal) {
                try {
                    // Savepoint per item: a failing item cannot abort the outer PostgreSQL transaction.
                    DB::transaction(function () use ($withdrawal, $request, &$processed, &$errors) {
                    $this->lockAndRefresh($withdrawal);

                    if ($withdrawal->status !== 'pending') {
                        $errors[] = "Withdrawal {$withdrawal->reference}: No longer pending";
                        return;
                    }

                    if ($request->action === 'approve') {
                        // Get user's wallet
                        $wallet = Wallet::where('user_id', $withdrawal->user_id)
                            ->where('currency_id', $withdrawal->currency_id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        // Check if user still has sufficient balance
                        if (bccomp($withdrawal->amount, $wallet->balance, 8) > 0) {
                            $errors[] = "Withdrawal {$withdrawal->reference}: Insufficient balance";
                            return;
                        }

                        // Debit the wallet
                        $this->walletService->debit(
                            wallet: $wallet,
                            amount: (string) $withdrawal->amount,
                            type: 'withdrawal',
                            refType: 'withdraw_request',
                            refId: $withdrawal->id,
                            note: "Bulk withdrawal approved: {$withdrawal->reference}",
                            createdBy: auth()->id()
                        );
                    }

                    // Update withdrawal request
                    $withdrawal->update([
                        'status' => $request->action === 'approve' ? 'approved' : 'rejected',
                        'admin_notes' => $request->admin_notes,
                        'approved_by' => auth()->id(),
                        'approved_at' => now()
                    ]);

                    $processed++;
                    });
                } catch (\Exception $e) {
                    $errors[] = "Withdrawal {$withdrawal->reference}: " . $e->getMessage();
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => "Successfully {$request->action}d {$processed} withdrawals",
            'processed_count' => $processed,
            'errors' => $errors
        ]);
    }

    /**
     * Get withdrawal statistics
     */
    public function statistics(): JsonResponse
    {
        $stats = [
            'total_pending' => WithdrawRequest::where('status', 'pending')->count(),
            'total_approved' => WithdrawRequest::where('status', 'approved')->count(),
            'total_processing' => WithdrawRequest::where('status', 'processing')->count(),
            'total_completed' => WithdrawRequest::where('status', 'completed')->count(),
            'total_rejected' => WithdrawRequest::where('status', 'rejected')->count(),
            'today_withdrawals' => WithdrawRequest::whereDate('created_at', today())->count(),
            'pending_amount' => WithdrawRequest::where('status', 'pending')->sum('amount'),
            'approved_amount' => WithdrawRequest::whereIn('status', ['approved', 'processing'])->sum('amount'),
            'completed_amount' => WithdrawRequest::where('status', 'completed')->sum('amount'),
        ];

        return response()->json([
            'success' => true,
            'statistics' => $stats
        ]);
    }
}
