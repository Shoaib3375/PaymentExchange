<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\PermissionChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * FE-M10: Governance summary endpoint.
 *
 * GET /api/v1/admin/governance/summary
 *
 * Returns counts for the governance dashboard. All values are integers.
 */
class GovernanceSummaryController extends Controller
{
    /**
     * GET /api/v1/admin/governance/summary
     */
    public function summary(): JsonResponse
    {
        $today = Carbon::today();
        $thirtyDaysAgo = Carbon::now()->subDays(30);
        $sevenDaysAgo  = Carbon::now()->subDays(7);

        $pendingApprovals = ApprovalRequest::whereIn('status', ['PENDING', 'ESCALATED'])
            ->count();

        $completedToday = ApprovalRequest::where('status', 'APPROVED')
            ->whereDate('decided_at', $today)
            ->count();

        $rejectedToday = ApprovalRequest::where('status', 'REJECTED')
            ->whereDate('decided_at', $today)
            ->count();

        $emergencyOverridesLast30 = ApprovalRequest::where('emergency_override', true)
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->count();

        $permissionChangesLast7 = PermissionChange::where('created_at', '>=', $sevenDaysAgo)
            ->count();

        return response()->json([
            'pending_approvals'              => $pendingApprovals,
            'completed_approvals_today'      => $completedToday,
            'rejected_today'                 => $rejectedToday,
            'emergency_overrides_last_30_days' => $emergencyOverridesLast30,
            'permission_changes_last_7_days' => $permissionChangesLast7,
        ]);
    }
}
