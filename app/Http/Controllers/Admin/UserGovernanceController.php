<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PermissionChange;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FE-M09b: Admin endpoints for revoking roles and permissions.
 *
 * Both endpoints require auth:api middleware (applied in routes/api.php).
 * POST /api/admin/users/{user}/revoke-role       — Requires manage-roles permission.
 * POST /api/admin/users/{user}/revoke-permission — Requires manage-permissions permission.
 */
class UserGovernanceController extends Controller
{
    /**
     * POST /api/admin/users/{user}/revoke-role
     * Body: { role: string, reason: string }
     * Requires: manage-roles
     */
    public function revokeRole(Request $request, User $user): JsonResponse
    {
        $this->authorize('manage-roles');

        $data = $request->validate([
            'role'   => 'required|string|max:100',
            'reason' => 'required|string|max:1000',
        ]);

        // Phase 2B-3 (O6): the revocation, its history row and its audit row commit together.
        DB::transaction(function () use ($user, $data, $request) {
            $user->removeRole($data['role']);

            PermissionChange::create([
                'user_id'            => $user->id,
                'changed_by'         => $request->user()->id,
                'action'             => 'ROLE_REMOVED',
                'permission_or_role' => $data['role'],
                'reason'             => $data['reason'],
                'ip_address'         => $request->ip(),
            ]);
        });

        return response()->json([
            'message' => "Role '{$data['role']}' revoked from user {$user->id}.",
        ]);
    }

    /**
     * POST /api/admin/users/{user}/revoke-permission
     * Body: { permission: string, reason: string }
     * Requires: manage-permissions
     */
    public function revokePermission(Request $request, User $user): JsonResponse
    {
        $this->authorize('manage-permissions');

        $data = $request->validate([
            'permission' => 'required|string|max:100',
            'reason'     => 'required|string|max:1000',
        ]);

        // Phase 2B-3 (O6): the revocation, its history row and its permission.revoked audit row commit together.
        DB::transaction(function () use ($user, $data, $request) {
            $user->revokePermissionTo($data['permission']);

            PermissionChange::create([
                'user_id'            => $user->id,
                'changed_by'         => $request->user()->id,
                'action'             => 'REVOKED',
                'permission_or_role' => $data['permission'],
                'reason'             => $data['reason'],
                'ip_address'         => $request->ip(),
            ]);
        });

        return response()->json([
            'message' => "Permission '{$data['permission']}' revoked from user {$user->id}.",
        ]);
    }
}
