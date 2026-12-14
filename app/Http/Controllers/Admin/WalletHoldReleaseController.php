<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\Fintech\ManualHoldReleaseException;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\ManualHoldReleaseService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Maker-checker manual release of stranded withdrawal holds (Phase 2). Routes require the
 * release-wallet-hold permission (finance roles and super_admin only).
 */
class WalletHoldReleaseController extends Controller
{
    public function __construct(
        private readonly ManualHoldReleaseService $service,
        private readonly ApprovalRequestService $approvals,
    ) {}

    /** POST admin/wallet-holds/release-requests (maker). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'hold_id' => 'required|integer',
            'withdrawal_id' => 'required|integer',
            'withdrawal_reference' => 'required|string|max:100',
            'reason' => 'required|string|max:1000',
        ]);

        try {
            $approval = $this->service->submit(
                (int) $request->user()->id,
                (int) $data['hold_id'],
                (int) $data['withdrawal_id'],
                $data['withdrawal_reference'],
                $data['reason'],
            );
        } catch (ManualHoldReleaseException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        }

        return response()->json(['data' => $approval], 201);
    }

    /** POST admin/wallet-holds/release-requests/{id}/approve (checker): approves and executes atomically. */
    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|max:1000',
            'step_up_token' => 'nullable|string',
        ]);

        try {
            $approval = $this->service->approveAndExecute($id, (int) $request->user()->id, $data['reason'], $data['step_up_token'] ?? null);
        } catch (ManualHoldReleaseException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }

    /** POST admin/wallet-holds/release-requests/{id}/reject (checker): plain rejection, no hold change. */
    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        $existing = ApprovalRequest::findOrFail($id);
        if ($existing->operation_type !== ManualHoldReleaseService::OPERATION) {
            return response()->json(['message' => 'This is not a manual hold release request.', 'code' => 'wrong_operation_type'], 422);
        }

        try {
            $approval = $this->approvals->reject($id, (int) $request->user()->id, $data['reason']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }
}
