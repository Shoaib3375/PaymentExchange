<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exceptions\ApprovalBindingException;
use App\Models\ApprovalRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\ManualHoldReleaseService;
use App\Services\Fintech\RepairWithdrawalHold;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FE-M09b: Maker-Checker admin API endpoints.
 *
 * All routes require auth:api middleware (applied in routes/api.php).
 * Individual actions are permission-gated via can: middleware.
 */
class ApprovalRequestController extends Controller
{
    public function __construct(private readonly ApprovalRequestService $service) {}

    /** MANUAL_HOLD_RELEASE and HOLD_REPAIR can only be filed and executed through their dedicated wallet-holds endpoints. */
    private function useDedicatedEndpoint(): JsonResponse
    {
        return response()->json([
            'message' => 'Manual hold release and hold repair requests must use the dedicated wallet-holds/release-requests and wallet-holds/repair-requests endpoints.',
            'code'    => 'use_dedicated_endpoint',
        ], 422);
    }

    /**
     * GET /api/v1/admin/approval-requests
     * Paginated list with optional filters: status, type, maker_id.
     * Requires: view-maker-checker
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('view-maker-checker');

        $query = ApprovalRequest::with(['maker:id,name,email', 'checker:id,name,email'])
            ->orderByDesc('created_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($type = $request->query('type')) {
            $query->where('operation_type', $type);
        }

        if ($makerId = $request->query('maker_id')) {
            $query->where('maker_id', (int) $makerId);
        }

        $results = $query->paginate($request->integer('per_page', 20));

        return response()->json($results);
    }

    /**
     * GET /api/v1/admin/approval-requests/{id}
     * Requires: view-maker-checker
     */
    public function show(string $id): JsonResponse
    {
        $this->authorize('view-maker-checker');

        $request = ApprovalRequest::with([
            'maker:id,name,email',
            'checker:id,name,email',
            'escalatedTo:id,name,email',
        ])->findOrFail($id);

        return response()->json(['data' => $request]);
    }

    /**
     * POST /api/v1/admin/approval-requests
     * Submit a new approval request (maker action).
     * Requires: approve-maker-checker
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('approve-maker-checker');

        $data = $request->validate([
            'operation_type'   => 'required|string',
            'payload'          => 'required|array',
            'expires_in_hours' => 'nullable|integer|min:1|max:168',
            'requires_step_up' => 'nullable|boolean',
            'metadata'         => 'nullable|array',
        ]);

        if (in_array($data['operation_type'], [ManualHoldReleaseService::OPERATION, RepairWithdrawalHold::OPERATION], true)) {
            return $this->useDedicatedEndpoint();
        }

        $expiresAt = Carbon::now()->addHours($data['expires_in_hours'] ?? 24);

        try {
            $approval = $this->service->submit(
                type:          $data['operation_type'],
                makerId:       $request->user()->id,
                payload:       $data['payload'],
                expiresAt:     $expiresAt,
                requiresStepUp: (bool) ($data['requires_step_up'] ?? false),
            );
        } catch (ApprovalBindingException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code'    => $e->errorCode,
                'errors'  => ['payload' => [$e->getMessage()]],
            ], 422);
        }

        return response()->json(['data' => $approval], 201);
    }

    /**
     * POST /api/v1/admin/approval-requests/{id}/approve
     * Requires: approve-maker-checker
     */
    public function approve(Request $request, string $id): JsonResponse
    {
        $this->authorize('approve-maker-checker');

        $data = $request->validate([
            'reason'        => 'required|string|max:1000',
            'step_up_token' => 'nullable|string',
        ]);

        if (ApprovalRequest::whereKey($id)->whereIn('operation_type', [ManualHoldReleaseService::OPERATION, RepairWithdrawalHold::OPERATION])->exists()) {
            return $this->useDedicatedEndpoint();
        }

        try {
            $approval = $this->service->approve(
                requestId:    $id,
                checkerId:    $request->user()->id,
                reason:       $data['reason'],
                stepUpToken:  $data['step_up_token'] ?? null,
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }

    /**
     * POST /api/v1/admin/approval-requests/{id}/reject
     * Requires: approve-maker-checker
     */
    public function reject(Request $request, string $id): JsonResponse
    {
        $this->authorize('approve-maker-checker');

        $data = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        try {
            $approval = $this->service->reject(
                requestId: $id,
                checkerId: $request->user()->id,
                reason:    $data['reason'],
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }

    /**
     * POST /api/v1/admin/approval-requests/{id}/escalate
     * Requires: approve-maker-checker
     */
    public function escalate(Request $request, string $id): JsonResponse
    {
        $this->authorize('approve-maker-checker');

        $data = $request->validate([
            'escalate_to_id' => 'required|integer|exists:users,id',
            'reason'         => 'required|string|max:1000',
        ]);

        try {
            $approval = $this->service->escalate(
                requestId:      $id,
                escalatedToId:  (string) $data['escalate_to_id'],
                reason:         $data['reason'],
                actorId:        $request->user()->id,
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }

    /**
     * POST /api/v1/admin/approval-requests/{id}/emergency-override
     * Requires: emergency-override
     */
    public function emergencyOverride(Request $request, string $id): JsonResponse
    {
        $this->authorize('emergency-override');

        $data = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        if (ApprovalRequest::whereKey($id)->whereIn('operation_type', [ManualHoldReleaseService::OPERATION, RepairWithdrawalHold::OPERATION])->exists()) {
            return $this->useDedicatedEndpoint();
        }

        try {
            $approval = $this->service->emergencyOverride(
                requestId: $id,
                actorId:   $request->user()->id,
                reason:    $data['reason'],
            );
        } catch (\DomainException $e) {
            // Phase 2B-3: under enforcement a non-PENDING request (or a missing permission) is a 422.
            // With enforce off the exception keeps propagating exactly as before.
            if (! config('fintech.governance.enforce', false)) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $approval]);
    }
}
