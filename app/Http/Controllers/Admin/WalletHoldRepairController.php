<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\Fintech\HoldRepairException;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\RepairWithdrawalHold;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Maker-checker repair of an approved withdrawal that still has an active hold (Phase 2B-1, O4).
 * Routes require the repair-wallet-hold permission (finance_admin and super_admin only) and the
 * repair switch fintech.wallet.withdrawal_holds.repair_enabled (default false).
 * The repair runs ONLY inside the checker's approve call.
 */
class WalletHoldRepairController extends Controller
{
    public function __construct(
        private readonly RepairWithdrawalHold $service,
        private readonly ApprovalRequestService $approvals,
    ) {}

    /** POST admin/wallet-holds/repair-requests (maker). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'withdrawal_id' => 'required|integer',
            'withdrawal_reference' => 'required|string|max:100',
            'reason' => 'required|string|max:1000',
        ]);

        try {
            $approval = $this->service->submit(
                (int) $request->user()->id,
                (int) $data['withdrawal_id'],
                $data['withdrawal_reference'],
                $data['reason'],
            );
        } catch (HoldRepairException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        }

        return response()->json(['data' => $approval], 201);
    }

    /** POST admin/wallet-holds/repair-requests/{id}/approve (checker): approves and repairs atomically. */
    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|max:1000',
            'step_up_token' => 'nullable|string',
        ]);

        try {
            $done = $this->service->approveAndExecute($id, (int) $request->user()->id, $data['reason'], $data['step_up_token'] ?? null);
        } catch (HoldRepairException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $done['approval'],
            'result' => [
                'outcome' => $done['result']['outcome'],
                'branch' => $done['result']['branch'],
                'hold_id' => $done['result']['hold_id'],
                'case_id' => $done['result']['case_id'],
            ],
        ]);
    }

    /** POST admin/wallet-holds/repair-requests/{id}/reject (checker): plain rejection, no change. */
    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        $existing = ApprovalRequest::findOrFail($id);
        if ($existing->operation_type !== RepairWithdrawalHold::OPERATION) {
            return response()->json(['message' => 'This is not a hold repair request.', 'code' => 'wrong_operation_type'], 422);
        }

        try {
            $approval = $this->approvals->reject($id, (int) $request->user()->id, $data['reason']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }
}
