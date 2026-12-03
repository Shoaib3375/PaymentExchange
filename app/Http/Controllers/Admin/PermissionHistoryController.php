<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PermissionChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FE-M09a: Permission change history API.
 *
 * GET /api/admin/permission-history
 *   Returns a paginated list of permission_changes rows (15 per page).
 *   Optional query params:
 *     user_id  — filter to a specific user
 *     action   — filter by action (GRANTED|REVOKED|ROLE_ASSIGNED|ROLE_REMOVED)
 *     from     — lower bound on created_at (ISO date or datetime)
 *     to       — upper bound on created_at (ISO date or datetime)
 *
 * Protected by: auth:sanctum + can:view-permission-history
 */
class PermissionHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'action'  => ['nullable', 'string', 'in:GRANTED,REVOKED,ROLE_ASSIGNED,ROLE_REMOVED'],
            'from'    => ['nullable', 'date'],
            'to'      => ['nullable', 'date'],
        ]);

        $query = PermissionChange::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }

        if ($request->filled('action')) {
            $query->where('action', $request->input('action'));
        }

        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->input('to'));
        }

        $results = $query->paginate(15);

        return response()->json([
            'success' => true,
            'data'    => $results,
        ]);
    }
}
