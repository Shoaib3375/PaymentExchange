<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only financial audit log endpoint.
 *
 * GET /api/v1/admin/audit-log
 *
 * Protected by the existing admin middleware group
 * (auth:sanctum + admin + throttle:admin).
 *
 * Permission stub: when M09a enables permission enforcement, uncomment the
 * $this->authorize / abort_if call below. The 'view-audit-log' permission
 * is seeded in the M03 migration and can be enabled without a code change.
 *
 * No modification endpoints. This controller exposes only GET.
 *
 * Design ref: m03-design.md §E.
 */
final class FinancialAuditLogController extends Controller
{
    private const DEFAULT_PER_PAGE = 25;
    private const MAX_PER_PAGE     = 100;

    /**
     * List financial audit entries with optional filters.
     *
     * Filters (all optional, combinable):
     *   entity_type    string   e.g. "WithdrawRequest"
     *   entity_id      string   e.g. "123"
     *   actor_id       int
     *   action         string   exact match; trailing '*' is a prefix wildcard
     *   date_from      ISO 8601 created_at >=
     *   date_to        ISO 8601 created_at <=
     *   correlation_id string   exact match
     *   stream_id      string   exact match
     *   per_page       int      1–100, default 25
     *   page           int      default 1
     *
     * Response:
     *   { data: [...], meta: { current_page, per_page, total } }
     *
     * No PII fields are present in financial_audit_entries (enforced at write time).
     * Amount values in before_state/after_state are decimal strings.
     * No float casting is applied.
     */
    public function index(Request $request): JsonResponse
    {
        // ── Permission stub (M09a) ────────────────────────────────────────────
        // Uncomment when M09a enforces the permission:
        // abort_if(! $request->user()?->can('view-audit-log'), 403, 'Forbidden: view-audit-log');

        $validated = $request->validate([
            'entity_type'    => 'nullable|string|max:128',
            'entity_id'      => 'nullable|string|max:64',
            'actor_id'       => 'nullable|integer|min:1',
            'action'         => 'nullable|string|max:128',
            'date_from'      => 'nullable|date',
            'date_to'        => 'nullable|date',
            'correlation_id' => 'nullable|string|max:64',
            'stream_id'      => 'nullable|string|max:64',
            'per_page'       => 'nullable|integer|min:1|max:' . self::MAX_PER_PAGE,
            'page'           => 'nullable|integer|min:1',
        ]);

        $perPage = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);
        $page    = (int) ($validated['page'] ?? 1);
        $offset  = ($page - 1) * $perPage;

        $query  = DB::table('financial_audit_entries');
        $params = [];

        // ── Filters ───────────────────────────────────────────────────────────

        if (isset($validated['entity_type'])) {
            // Allow partial class name match (e.g. "WithdrawRequest" matches
            // "App\Models\WithdrawRequest") for convenience.
            if (str_contains($validated['entity_type'], '\\')) {
                $query->where('entity_type', $validated['entity_type']);
            } else {
                $query->where('entity_type', 'like', '%' . $validated['entity_type']);
            }
        }

        if (isset($validated['entity_id'])) {
            $query->where('entity_id', $validated['entity_id']);
        }

        if (isset($validated['actor_id'])) {
            $query->where('actor_id', (int) $validated['actor_id']);
        }

        if (isset($validated['action'])) {
            $action = $validated['action'];
            if (str_ends_with($action, '*')) {
                // Prefix wildcard: "withdrawal.*" → LIKE 'withdrawal.%'
                $query->where('action', 'like', rtrim($action, '*') . '%');
            } else {
                $query->where('action', $action);
            }
        }

        if (isset($validated['date_from'])) {
            $query->where('created_at', '>=', $validated['date_from']);
        }

        if (isset($validated['date_to'])) {
            $query->where('created_at', '<=', $validated['date_to']);
        }

        if (isset($validated['correlation_id'])) {
            $query->where('correlation_id', $validated['correlation_id']);
        }

        if (isset($validated['stream_id'])) {
            $query->where('stream_id', $validated['stream_id']);
        }

        // ── Pagination ────────────────────────────────────────────────────────

        $total = $query->count();

        $rows = $query
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->offset($offset)
            ->limit($perPage)
            ->get();

        // ── Shape the response ────────────────────────────────────────────────
        // before_state / after_state are stored as JSONB; decode to arrays.
        // All amounts within those fields are stored as decimal strings by the
        // observers (no float casting here).

        $data = $rows->map(function (object $row): array {
            return [
                'id'                     => $row->id,
                'stream_id'              => $row->stream_id,
                'sequence'               => $row->sequence,
                'prev_hash'              => $row->prev_hash,
                'entry_hash'             => $row->entry_hash,
                'actor_id'               => $row->actor_id,
                'actor_type'             => $row->actor_type,
                'action'                 => $row->action,
                'entity_type'            => $row->entity_type,
                'entity_id'              => $row->entity_id,
                'before_state'           => $this->decodeJsonb($row->before_state),
                'after_state'            => $this->decodeJsonb($row->after_state),
                'reason'                 => $row->reason,
                'source_ip'              => $row->source_ip,
                'request_id'             => $row->request_id,
                'correlation_id'         => $row->correlation_id,
                'related_transaction_id' => $row->related_transaction_id,
                'approval_reference'     => $row->approval_reference,
                'created_at'             => $row->created_at,
            ];
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
            ],
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function decodeJsonb(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
        }
        return $value;
    }
}
