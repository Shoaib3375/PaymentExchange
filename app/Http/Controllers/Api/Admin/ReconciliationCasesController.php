<?php

namespace App\Http\Controllers\Api\Admin;

use App\Models\Order;
use App\Models\ReconciliationCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin controller for reconciliation cases (M12).
 *
 * Provides visibility and resolution tools for swap-specific reconciliation
 * problems detected by SwapReconciliationService.
 *
 * All endpoints are admin-only. Actions are logged.
 *
 * Routes (registered in routes/api.php under /v1/admin/):
 *   GET  reconciliation-cases                   — list all cases (filterable)
 *   GET  reconciliation-cases/{case}             — show a single case
 *   POST reconciliation-cases/{case}/resolve     — resolve with a reason
 *   POST reconciliation-cases/{case}/escalate    — escalate to action_required
 *   POST reconciliation-cases/{case}/investigate — mark as investigating
 *   GET  reconciliation-cases/summary            — counts by type/severity
 */
class ReconciliationCasesController
{
    /**
     * GET /v1/admin/reconciliation-cases
     *
     * List all reconciliation cases.
     * Default: only open cases, newest first.
     */
    public function index(Request $request): JsonResponse
    {
        $query = ReconciliationCase::with(['order', 'assignee', 'resolver'])
            ->latest();

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        } else {
            // Default: only open cases
            $query->open();
        }

        if ($request->boolean('include_resolved', false)) {
            $query = ReconciliationCase::with(['order', 'assignee', 'resolver'])->latest();
            if ($request->filled('status')) {
                $query->where('status', $request->string('status'));
            }
        }

        if ($request->filled('case_type')) {
            $query->where('case_type', $request->string('case_type'));
        }

        if ($request->filled('severity')) {
            $query->where('severity', $request->string('severity'));
        }

        if ($request->filled('provider')) {
            $query->where('provider_identifier', $request->string('provider'));
        }

        if ($request->filled('order_uuid')) {
            $order = Order::where('uuid', $request->string('order_uuid'))->first();
            if ($order) {
                $query->forOrder($order->id);
            }
        }

        $cases = $query->paginate(50);

        return response()->json([
            'data' => $cases->map(fn ($c) => $this->format($c)),
            'meta' => [
                'current_page' => $cases->currentPage(),
                'last_page'    => $cases->lastPage(),
                'total'        => $cases->total(),
            ],
        ]);
    }

    /**
     * GET /v1/admin/reconciliation-cases/summary
     *
     * Dashboard-ready counts by severity and case_type.
     */
    public function summary(): JsonResponse
    {
        $total = ReconciliationCase::open()->count();

        $bySeverity = ReconciliationCase::open()
            ->selectRaw('severity, COUNT(*) as count')
            ->groupBy('severity')
            ->pluck('count', 'severity');

        $byType = ReconciliationCase::open()
            ->selectRaw('case_type, COUNT(*) as count')
            ->groupBy('case_type')
            ->orderByRaw('COUNT(*) DESC')
            ->pluck('count', 'case_type');

        return response()->json([
            'open_total'  => $total,
            'by_severity' => $bySeverity,
            'by_type'     => $byType,
        ]);
    }

    /**
     * GET /v1/admin/reconciliation-cases/{case}
     *
     * Show a single case with full order context.
     */
    public function show(ReconciliationCase $reconciliationCase): JsonResponse
    {
        $reconciliationCase->load(['order.sellCurrency', 'order.buyCurrency', 'order.sellNetwork', 'order.buyNetwork', 'order.events', 'assignee', 'resolver']);

        return response()->json($this->format($reconciliationCase, detailed: true));
    }

    /**
     * POST /v1/admin/reconciliation-cases/{case}/resolve
     *
     * Resolve a case. Requires a mandatory resolution reason (audit trail).
     */
    public function resolve(Request $request, ReconciliationCase $reconciliationCase): JsonResponse
    {
        $data = $request->validate([
            'resolution' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        if ($reconciliationCase->isResolved()) {
            return response()->json(['message' => 'Case is already resolved.'], 422);
        }

        $reconciliationCase->resolve($request->user()->id, $data['resolution']);

        activity()
            ->performedOn($reconciliationCase)
            ->causedBy($request->user())
            ->withProperties(['resolution' => $data['resolution']])
            ->log('Reconciliation case resolved');

        return response()->json($this->format($reconciliationCase->fresh()));
    }

    /**
     * POST /v1/admin/reconciliation-cases/{case}/escalate
     *
     * Escalate to action_required — flags it as needing immediate attention.
     */
    public function escalate(Request $request, ReconciliationCase $reconciliationCase): JsonResponse
    {
        if ($reconciliationCase->isResolved()) {
            return response()->json(['message' => 'Cannot escalate a resolved case.'], 422);
        }

        $reconciliationCase->escalate();

        activity()
            ->performedOn($reconciliationCase)
            ->causedBy($request->user())
            ->log('Reconciliation case escalated');

        return response()->json($this->format($reconciliationCase->fresh()));
    }

    /**
     * POST /v1/admin/reconciliation-cases/{case}/investigate
     *
     * Mark as under active investigation.
     */
    public function investigate(Request $request, ReconciliationCase $reconciliationCase): JsonResponse
    {
        if ($reconciliationCase->isResolved()) {
            return response()->json(['message' => 'Cannot investigate a resolved case.'], 422);
        }

        $reconciliationCase->investigate();

        activity()
            ->performedOn($reconciliationCase)
            ->causedBy($request->user())
            ->log('Reconciliation case marked as investigating');

        return response()->json($this->format($reconciliationCase->fresh()));
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function format(ReconciliationCase $case, bool $detailed = false): array
    {
        $base = [
            'id'                     => $case->id,
            'uuid'                   => $case->uuid,
            'order_uuid'             => $case->order?->uuid,
            'provider'               => $case->provider_identifier,
            'provider_transaction_id'=> $case->provider_transaction_id,
            'case_type'              => $case->case_type,
            'severity'               => $case->severity,
            'expected_state'         => $case->expected_state,
            'actual_state'           => $case->actual_state,
            'description'            => $case->description,
            'status'                 => $case->status,
            'assigned_to'            => $case->assignee?->name,
            'resolution'             => $case->resolution,
            'resolved_by'            => $case->resolver?->name,
            'resolved_at'            => $case->resolved_at?->toIso8601String(),
            'created_at'             => $case->created_at->toIso8601String(),
            'updated_at'             => $case->updated_at->toIso8601String(),
        ];

        if ($detailed) {
            $order = $case->order;
            $base['order'] = $order ? [
                'uuid'          => $order->uuid,
                'status'        => $order->status,
                'sell_currency' => $order->sellCurrency?->code,
                'buy_currency'  => $order->buyCurrency?->code,
                'sell_amount'   => (string) $order->sell_amount,
                'buy_amount'    => (string) $order->buy_amount,
                'settlement_txid' => $order->settlement_txid,
                'created_at'    => $order->created_at->toIso8601String(),
                'events'        => $order->events->map(fn ($e) => [
                    'from'       => $e->from_status,
                    'to'         => $e->to_status,
                    'actor_type' => $e->actor_type,
                    'reason'     => $e->reason,
                    'created_at' => $e->created_at->toIso8601String(),
                ]),
            ] : null;

            $base['metadata'] = $case->metadata;
        }

        return $base;
    }
}
