<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Exceptions\Fintech\AuditRequiredException;
use App\Exceptions\Fintech\AuditUnavailableException;
use App\Exceptions\Fintech\InsufficientAvailableBalanceException;
use App\Http\Middleware\RequirePermissionWhenGoverned;
use App\Support\Fintech\AuditActivationGate;
use App\Support\Fintech\LargeWithdrawalApproval;
use App\Services\Fintech\AvailableBalanceGuard;
use App\Services\Fintech\WithdrawalHoldCoordinator;
use App\Services\OutboxEventFactory;
use App\Services\WalletLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WithdrawRequestController extends Controller
{
    public function __construct(
        private WalletLedgerService $walletService,
        private WithdrawalHoldCoordinator $holdCoordinator,
        private AvailableBalanceGuard $balanceGuard
    ) {}

    /** Codes produced by the funds-reservation (hold) checks; single approve/reject map them to HTTP 409. */
    private const HOLD_CODES = [
        'HOLD_SERVICE_DISABLED', 'HOLD_EXPIRED', 'HOLD_AMOUNT_MISMATCH',
        'HOLD_MISSING', 'HOLD_STATE_INVALID', 'HOLD_NOT_ACTIVE',
    ];

    /** Phase 2B-3 (governance, enforce only): the actor owns the withdrawal and the action moves money. */
    private const SELF_ACTION_DENIED = 'SELF_ACTION_DENIED';

    private const SELF_ACTION_MESSAGE = 'Administrators cannot reject (refund or release) their own withdrawals while governance is enforced';

    private function holdConflict(array $result): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $result['code'], 'message' => $result['message']], 409);
    }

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

        // Everything below runs in ONE transaction (see approveLocked for lock order and checks).
        $actor = $request->user() ?? auth()->user();
        $result = DB::transaction(fn () => $this->approveLocked($withdrawRequest, $actor, $request->admin_notes));

        if ($result['status'] === 'failed') {
            if (in_array($result['code'], self::HOLD_CODES, true)) {
                return $this->holdConflict($result);
            }
            switch ($result['code']) {
                case 'GOVERNANCE_DENIED':
                    return response()->json(['message' => 'Governance approval required for large withdrawals'], 403);
                case 'OWNERSHIP_DENIED':
                    return response()->json(['message' => 'Wallet ownership verification failed for this withdrawal'], 403);
                case 'SELF_APPROVAL_DENIED':
                    return response()->json(['message' => 'Administrators cannot approve their own withdrawals'], 403);
                case 'NOT_PENDING':
                    throw ValidationException::withMessages(['status' => 'Only pending withdrawals can be approved']);
                case 'INSUFFICIENT_FUNDS':
                    throw ValidationException::withMessages(['amount' => 'User has insufficient balance for this withdrawal']);
                case InsufficientAvailableBalanceException::CODE:
                    // Existing validation shape plus an additive stable code (Phase 2B-2, O2).
                    return response()->json([
                        'message' => $result['message'],
                        'errors' => ['amount' => [$result['message']]],
                        'code' => $result['code'],
                    ], 422);
                default:
                    throw ValidationException::withMessages(['amount' => $result['message']]);
            }
        }

        if ($result['status'] === 'already_approved') {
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
     * Shared approval core for approve() and bulkAction(). MUST run inside a DB transaction owned
     * by the caller. Lock order: withdraw_requests row first, then the wallets row (the ledger
     * debit re-locks the same wallet row). The status re-check, governance gate, self-approval
     * check, ownership policy and amount revalidation all run AFTER the locks. Nothing is written
     * unless every check passes, so a 'failed' result is safe to commit.
     *
     * @return array{status:string,code:string,message:string} status: approved|already_approved|failed
     */
    private function approveLocked(WithdrawRequest $withdrawRequest, ?User $actor, ?string $adminNotes): array
    {
        $this->lockAndRefresh($withdrawRequest);

        // Idempotent repeat/concurrent approve: no second debit, outbox event or audit trail.
        if ($withdrawRequest->status === 'approved') {
            return $this->itemResult('already_approved', 'ALREADY_APPROVED', 'Withdrawal was already approved. No further action taken.');
        }

        if ($withdrawRequest->status !== 'pending') {
            return $this->itemResult('failed', 'NOT_PENDING', 'Only pending withdrawals can be approved');
        }

        $enforce = (bool) config('fintech.governance.enforce');

        if ($enforce) {
            // Phase 2B-3 (O6): enforcement while audit is off refuses with AUDIT_REQUIRED (no write).
            AuditActivationGate::assertSatisfied('withdrawal_approve');
        }

        // Separation of duties (active only under governance enforcement): an admin may not
        // approve a withdrawal that they requested themselves.
        if ($enforce && $actor !== null && (string) $actor->getKey() === (string) $withdrawRequest->user_id) {
            return $this->itemResult('failed', 'SELF_APPROVAL_DENIED', 'Administrators cannot approve their own withdrawals');
        }

        // FE-M09b shadow gate (evaluated under the lock): when governance is enforced and the
        // amount exceeds the threshold, require a pre-approved LARGE_WITHDRAWAL maker-checker
        // request bound to this withdrawal id, user and amount (shared rules: LargeWithdrawalApproval).
        $approvalUserId = null;
        if ($enforce && LargeWithdrawalApproval::exceedsThreshold($withdrawRequest)) {
            $matched = LargeWithdrawalApproval::findMatching($withdrawRequest);
            if ($matched === null) {
                return $this->itemResult('failed', 'GOVERNANCE_DENIED', 'Governance approval required for large withdrawals');
            }
            $approvalUserId = ((array) $matched->payload)['user_id'];
        }

        $wallet = Wallet::where('user_id', $withdrawRequest->user_id)
            ->where('currency_id', $withdrawRequest->currency_id)
            ->lockForUpdate()
            ->first();
        if ($wallet === null) {
            return $this->itemResult('failed', 'WALLET_NOT_FOUND', 'Wallet not found for this withdrawal');
        }

        // Revalidate ownership on the locked wallet row via the centralized policy
        // (withdrawal owner/currency, locked wallet, approval payload user, ledger history).
        if (Gate::forUser($actor)->denies('bindWallet', [$withdrawRequest, $wallet, $approvalUserId])) {
            return $this->itemResult('failed', 'OWNERSHIP_DENIED', 'Wallet ownership verification failed for this withdrawal');
        }

        // Revalidate amount on the locked row.
        if (! preg_match('/^\d+(\.\d+)?$/', (string) $withdrawRequest->amount) || bccomp((string) $withdrawRequest->amount, '0', 8) <= 0) {
            return $this->itemResult('failed', 'INVALID_AMOUNT', 'Withdrawal amount is invalid');
        }

        // Funds reservation (flag-gated; LEGACY and a no-op unless the withdrawal is hold-backed).
        $holdCtx = $this->holdCoordinator->classify($withdrawRequest);
        $holdFailure = $this->holdCoordinator->approveFailure($holdCtx, $withdrawRequest, $wallet);
        if ($holdFailure !== null) {
            return $this->itemResult('failed', $holdFailure[0], $holdFailure[1]);
        }

        // Check if user still has sufficient balance
        // (a hold-backed withdrawal compares against TOTAL: its own reservation is already inside reserved.)
        if (bccomp((string) $withdrawRequest->amount, (string) $wallet->balance, 8) > 0) {
            return $this->itemResult('failed', 'INSUFFICIENT_FUNDS', 'User has insufficient balance for this withdrawal');
        }

        // Phase 2B-2 (O2, holds on only): a LEGACY (non-hold) approval may not spend funds reserved by
        // other holds. Checked on the locked wallet before any write, so a refusal is a clean 'failed'.
        $refusal = $holdCtx['hold'] === null ? $this->balanceGuard->shortfall($wallet, (string) $withdrawRequest->amount) : null;
        if ($refusal !== null) {
            $this->balanceGuard->logRefusal($wallet, $refusal, 'withdrawal_approve_precheck');

            return $this->itemResult('failed', InsufficientAvailableBalanceException::CODE, InsufficientAvailableBalanceException::MESSAGE);
        }

        // Debit the wallet amount (this will reduce available balance). A hold-backed withdrawal
        // consumes its own hold (O2 exemption, verified under the wallet lock).
        if ($holdCtx['hold'] !== null) {
            $this->walletService->debitConsumingHold(
                wallet: $wallet,
                amount: (string) $withdrawRequest->amount,
                holdId: (int) $holdCtx['hold']->id,
                type: 'withdrawal',
                refType: 'withdraw_request',
                refId: $withdrawRequest->id,
                note: "Withdrawal approved: {$withdrawRequest->reference}",
                createdBy: $actor?->getKey()
            );
        } else {
            $this->walletService->debit(
                wallet: $wallet,
                amount: (string) $withdrawRequest->amount,
                type: 'withdrawal',
                refType: 'withdraw_request',
                refId: $withdrawRequest->id,
                note: "Withdrawal approved: {$withdrawRequest->reference}",
                createdBy: $actor?->getKey()
            );
        }

        // Same transaction as the debit: consume exactly this withdrawal's hold.
        if ($holdCtx['hold'] !== null) {
            $this->holdCoordinator->settleOnApprove($holdCtx['hold'], (string) $withdrawRequest->amount, (int) ($actor?->getKey() ?? 0));
        }

        // Update withdrawal request (the model's activity log records the status transition).
        $withdrawRequest->update([
            'status' => 'approved',
            'admin_notes' => $adminNotes,
            'approved_by' => $actor?->getKey(),
            'approved_at' => now()
        ]);

        OutboxEvent::create([
            'event_id'   => (string) Str::uuid(),
            'event_type' => 'withdrawal.approved',
            'payload'    => OutboxEventFactory::withdrawalApproved(
                $withdrawRequest, $actor?->getKey()
            ),
        ]);

        return $this->itemResult('approved', 'APPROVED', 'Withdrawal approved');
    }

    /** @return array{status:string,code:string,message:string} */
    private function itemResult(string $status, string $code, string $message): array
    {
        return ['status' => $status, 'code' => $code, 'message' => $message];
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

        $result = DB::transaction(function () use ($withdrawRequest, $request) {
            $this->lockAndRefresh($withdrawRequest);

            if (in_array($withdrawRequest->status, ['completed', 'rejected'])) {
                throw ValidationException::withMessages([
                    'status' => 'Completed or already rejected withdrawals cannot be rejected'
                ]);
            }

            return $this->applyReject($withdrawRequest, $request->user() ?? auth()->user(), $request->admin_notes);
        });

        if ($result['status'] === 'failed') {
            if ($result['code'] === self::SELF_ACTION_DENIED) {
                return response()->json(['success' => false, 'code' => $result['code'], 'message' => $result['message']], 403);
            }

            return $this->holdConflict($result);
        }

        return response()->json([
            'success' => true,
            'message' => 'Withdrawal rejected successfully' . 
                        ($withdrawRequest->status === 'approved' ? '. Funds have been refunded to user.' : ''),
            'withdrawal' => $withdrawRequest->load(['user:id,name,email', 'currency:id,code,name'])
        ]);
    }

    /**
     * Reject core shared by reject() and bulkAction(). Runs inside the caller's transaction with the
     * row already locked and the status already checked. Refunds the wallet when funds were debited.
     */
    private function applyReject(WithdrawRequest $withdrawRequest, ?User $actor, ?string $adminNotes): array
    {
        $enforce = (bool) config('fintech.governance.enforce');
        if ($enforce) {
            // Phase 2B-3 (O6): enforcement while audit is off refuses with AUDIT_REQUIRED (no write).
            AuditActivationGate::assertSatisfied('withdrawal_reject');
        }
        $isSelf = $enforce && $actor !== null && (string) $actor->getKey() === (string) $withdrawRequest->user_id;

        // Phase 2B-3 (governance, enforce only): a reject that MOVES MONEY (refund of an approved/processing
        // withdrawal) may not be performed by the withdrawal owner. Checked before any write.
        if ($isSelf && in_array($withdrawRequest->status, ['approved', 'processing'], true)) {
            return $this->itemResult('failed', self::SELF_ACTION_DENIED, self::SELF_ACTION_MESSAGE);
        }

        // A PENDING hold-backed withdrawal has had no debit: release its reservation (same
        // transaction as the status change) and refund nothing. Approved/processing withdrawals keep
        // today's refund semantics and leave their SETTLED hold alone. Classification runs before
        // any write, so a hold failure returns without side effects.
        $holdCtx = ['class' => WithdrawalHoldCoordinator::LEGACY, 'hold' => null];
        if ($withdrawRequest->status === 'pending') {
            $holdCtx = $this->holdCoordinator->classify($withdrawRequest);
            $holdFailure = $this->holdCoordinator->rejectFailure($holdCtx);
            if ($holdFailure !== null) {
                return $this->itemResult('failed', $holdFailure[0], $holdFailure[1]);
            }
            // Same rule for a pending reject that releases a reservation (money becomes spendable again).
            // A legacy pending reject without a hold moves no money and stays allowed.
            if ($isSelf && $this->holdCoordinator->needsRelease($holdCtx)) {
                return $this->itemResult('failed', self::SELF_ACTION_DENIED, self::SELF_ACTION_MESSAGE);
            }
            if ($this->holdCoordinator->needsRelease($holdCtx)) {
                $this->holdCoordinator->releaseOnReject($holdCtx['hold'], (string) $withdrawRequest->reference, (int) ($actor?->getKey() ?? 0));
            }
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
                createdBy: $actor?->getKey()
            );
        }

        // Update withdrawal request
        $withdrawRequest->update([
            'status' => 'rejected',
            'admin_notes' => $adminNotes,
            'rejected_by' => $actor?->getKey(),
            'rejected_at' => now(),
        ]);

        OutboxEvent::create([
            'event_id'   => (string) Str::uuid(),
            'event_type' => 'withdrawal.rejected',
            'payload'    => OutboxEventFactory::withdrawalRejected(
                $withdrawRequest, $adminNotes
            ),
        ]);

        return $this->itemResult('rejected', 'REJECTED', 'Withdrawal rejected');
    }

    /**
     * Bulk operations on withdrawal requests.
     *
     * Each withdrawal is processed independently, in ascending id order, in its own database
     * transaction (no lock is held across items; one item's failure never affects another).
     * Approve uses the same core as approve(); reject uses the same core as reject().
     */
    public function bulkAction(Request $request): JsonResponse
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
            'withdrawal_ids' => 'required|array|min:1',
            'withdrawal_ids.*' => 'exists:withdraw_requests,id',
            'admin_notes' => 'nullable|string|max:1000'
        ]);

        $actor = $request->user() ?? auth()->user();
        $action = $request->action;
        $notes = $request->admin_notes;

        // Phase 2B-3 (governance, enforce only; no-op otherwise): the permission depends on the body action
        // (same implementation as the governed.can route middleware), then the size cap, before any item runs.
        if ((bool) config('fintech.governance.enforce')) {
            $denied = RequirePermissionWhenGoverned::check($actor, $action === 'approve' ? 'approve-withdrawal' : 'reject-withdrawal');
            if ($denied !== null) {
                return $denied;
            }
            $max = (int) config('fintech.governance.bulk_max_items', 100);
            if (count($request->withdrawal_ids) > $max) {
                $message = "A bulk action may contain at most {$max} withdrawal ids while governance is enforced.";

                return response()->json([
                    'message' => $message,
                    'code' => 'BULK_LIMIT_EXCEEDED',
                    'errors' => ['withdrawal_ids' => [$message]],
                ], 422);
            }
        }

        $requestedIds = array_map('intval', array_values($request->withdrawal_ids));
        $uniqueIds = array_values(array_unique($requestedIds));
        sort($uniqueIds);
        $duplicates = array_count_values($requestedIds);

        $results = [];
        $auditStop = null;
        foreach ($uniqueIds as $id) {
            // Phase 2B-3 (O6): after an AUDIT_UNAVAILABLE / AUDIT_REQUIRED item nothing else is attempted.
            if ($auditStop !== null) {
                $results[] = ['id' => $id] + $this->itemResult('skipped', $auditStop, 'Not attempted: the financial audit trail is unavailable or required.');
                for ($i = 1; $i < $duplicates[$id]; $i++) {
                    $results[] = ['id' => $id] + $this->itemResult('skipped', 'DUPLICATE_ID', 'Duplicate id in request ignored');
                }

                continue;
            }

            try {
                $item = DB::transaction(function () use ($id, $action, $actor, $notes) {
                    $withdrawal = WithdrawRequest::findOrFail($id);

                    if ($action === 'approve') {
                        return $this->approveLocked($withdrawal, $actor, $notes);
                    }

                    $this->lockAndRefresh($withdrawal);
                    if ($withdrawal->status === 'rejected') {
                        return $this->itemResult('rejected', 'ALREADY_REJECTED', 'Withdrawal was already rejected. No further action taken.');
                    }
                    if ($withdrawal->status === 'completed') {
                        return $this->itemResult('failed', 'NOT_REJECTABLE', 'Completed withdrawals cannot be rejected');
                    }
                    return $this->applyReject($withdrawal, $actor, $notes);
                });
            } catch (ModelNotFoundException $e) {
                $item = $this->itemResult('failed', 'NOT_FOUND', 'Withdrawal or its wallet was not found');
            } catch (AuditUnavailableException|AuditRequiredException $e) {
                // The item's transaction has rolled back (no financial effect). Stop the batch.
                $auditStop = $e::CODE;
                $item = $this->itemResult('failed', $e::CODE, $e->getMessage());
            } catch (\Throwable $e) {
                report($e);
                $item = $this->itemResult('failed', 'ITEM_ERROR', $e instanceof ValidationException ? $e->getMessage() : 'Unexpected error while processing this withdrawal');
            }

            $results[] = ['id' => $id] + $item;
            for ($i = 1; $i < $duplicates[$id]; $i++) {
                $results[] = ['id' => $id] + $this->itemResult('skipped', 'DUPLICATE_ID', 'Duplicate id in request ignored');
            }
        }

        $count = fn (string $status) => count(array_filter($results, fn ($r) => $r['status'] === $status));
        $freshApproved = count(array_filter($results, fn ($r) => $r['status'] === 'approved'));
        $freshRejected = count(array_filter($results, fn ($r) => $r['status'] === 'rejected' && $r['code'] === 'REJECTED'));
        $counts = [
            'requested' => count($requestedIds),
            'approved' => $freshApproved,
            'already_approved' => $count('already_approved'),
            'rejected' => $count('rejected'),
            'failed' => $count('failed'),
            'skipped' => $count('skipped'),
        ];
        $processed = $freshApproved + $freshRejected;
        $succeeded = $counts['approved'] + $counts['already_approved'] + $counts['rejected'];
        $errors = [];
        foreach ($results as $r) {
            if ($r['status'] === 'failed') {
                $ref = WithdrawRequest::whereKey($r['id'])->value('reference') ?? $r['id'];
                $errors[] = "Withdrawal {$ref}: {$r['message']}";
            }
        }

        return response()->json([
            'success' => $counts['failed'] === 0 || $succeeded > 0,
            'message' => "Successfully {$action}d {$processed} withdrawals",
            'processed_count' => $processed,
            'errors' => $errors,
            'results' => $results,
            'counts' => $counts,
            'partial_failure' => $counts['failed'] > 0 && $succeeded > 0,
        ] + ($auditStop !== null ? ['code' => $auditStop] : []),
            ($auditStop !== null && $succeeded === 0) ? 503 : (($counts['failed'] > 0 && $succeeded === 0) ? 422 : 200));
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
