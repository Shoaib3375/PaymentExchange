<?php

namespace App\Http\Controllers\Api\Admin;

use App\Jobs\ReconcileWalletBalances;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Services\ReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Admin reconciliation dashboard.
 *
 * Ops staff can:
 *   - List reconciliation runs with break counts
 *   - Drill into individual items
 *   - Resolve individual breaks with a reason
 *   - Trigger a manual run for any date/scope
 *
 * Per 13_admin_operations.md daily checklist:
 *   Run reconciliation → review exceptions → review failed settlements.
 */
class ReconciliationController
{
    public function __construct(
        private readonly ReconciliationService $reconciliation,
    ) {}

    // ── Runs ──────────────────────────────────────────────────────────────────

    /** GET /v1/admin/reconciliation/runs */
    public function indexRuns(Request $request): JsonResponse
    {
        $query = ReconciliationRun::latest('started_at');

        if ($request->filled('scope')) {
            $query->where('scope', $request->string('scope'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('date')) {
            $query->whereDate('period_date', $request->string('date'));
        }

        $runs = $query->paginate(50);

        return response()->json([
            'data' => $runs->map(fn ($r) => $this->formatRun($r)),
            'meta' => ['current_page' => $runs->currentPage(), 'last_page' => $runs->lastPage(), 'total' => $runs->total()],
        ]);
    }

    /** GET /v1/admin/reconciliation/runs/{run} */
    public function showRun(ReconciliationRun $reconciliationRun): JsonResponse
    {
        return response()->json($this->formatRun($reconciliationRun, detailed: true));
    }

    /**
     * POST /v1/admin/reconciliation/runs
     *
     * Trigger a manual reconciliation run for a given date + scope.
     * Runs synchronously if scope is specified; dispatches to queue otherwise.
     */
    public function triggerRun(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date'  => ['required', 'date'],
            'scope' => ['nullable', Rule::in([
                'wallet_balance', 'ledger_invariant', 'order_ledger',
                'provider_exposure', 'webhook_events',
                // M12 swap-specific scopes
                'payout_missing', 'provider_status_mismatch',
                'deposit_mismatch', 'settlement_pending_too_long',
            ])],
            'async' => ['boolean'],
        ]);

        $date  = Carbon::parse($data['date']);
        $scope = $data['scope'] ?? null;
        $async = $data['async'] ?? false;

        if ($async) {
            $swapScopes = ['payout_missing', 'provider_status_mismatch', 'deposit_mismatch', 'settlement_pending_too_long'];
            if ($scope && in_array($scope, $swapScopes, true)) {
                \App\Jobs\RunSwapReconciliation::dispatch();
            } else {
                ReconcileWalletBalances::dispatch($date);
            }
            return response()->json(['message' => 'Reconciliation queued.'], 202);
        }

        if ($scope) {
            $run = $this->reconciliation->runScope($scope, $date);
            return response()->json($this->formatRun($run, detailed: true), 201);
        }

        $result = $this->reconciliation->runAll($date);

        return response()->json([
            'total_breaks' => $result['total_breaks'],
            'runs'         => array_map(fn ($r) => $this->formatRun($r), $result['runs']),
        ], 201);
    }

    // ── Items ─────────────────────────────────────────────────────────────────

    /** GET /v1/admin/reconciliation/items */
    public function indexItems(Request $request): JsonResponse
    {
        $query = ReconciliationItem::with('run')
            ->latest();

        if ($request->filled('run_id')) {
            $query->where('reconciliation_run_id', $request->integer('run_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('break_type')) {
            $query->where('break_type', $request->string('break_type'));
        }

        if ($request->filled('reference_type')) {
            $query->where('reference_type', $request->string('reference_type'));
        }

        // Default: only show non-matched (open breaks)
        if (! $request->boolean('include_matched', false)) {
            $query->where('break_type', '!=', 'matched')
                  ->where('status', '!=', 'resolved');
        }

        $items = $query->paginate(50);

        return response()->json([
            'data' => $items->map(fn ($i) => $this->formatItem($i)),
            'meta' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'total' => $items->total()],
        ]);
    }

    /** GET /v1/admin/reconciliation/items/{item} */
    public function showItem(ReconciliationItem $reconciliationItem): JsonResponse
    {
        return response()->json($this->formatItem($reconciliationItem));
    }

    /**
     * POST /v1/admin/reconciliation/items/{item}/resolve
     *
     * Mark a reconciliation break as resolved with a mandatory reason.
     * Per 13_admin_operations.md: manual resolution requires reason + operator.
     */
    public function resolveItem(Request $request, ReconciliationItem $reconciliationItem): JsonResponse
    {
        $data = $request->validate([
            'resolution_notes' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        if ($reconciliationItem->status === 'resolved') {
            return response()->json(['message' => 'Item is already resolved.'], 422);
        }

        $reconciliationItem->resolve($request->user()->id, $data['resolution_notes']);

        return response()->json($this->formatItem($reconciliationItem->fresh()));
    }

    // ── Treasury summary ──────────────────────────────────────────────────────

    /**
     * GET /v1/admin/reconciliation/treasury
     *
     * High-level treasury position per currency:
     *   customer liabilities, provider exposure, unsettled orders.
     */
    public function treasury(): JsonResponse
    {
        // Unsettled orders by currency
        $unsettled = \App\Models\Order::whereNotIn('status', \App\Models\Order::TERMINAL_STATUSES)
            ->selectRaw('sell_currency_id, SUM(sell_amount) as total_unsettled, COUNT(*) as order_count')
            ->groupBy('sell_currency_id')
            ->with('sellCurrency')
            ->get()
            ->map(fn ($row) => [
                'currency'         => $row->sellCurrency?->code,
                'total_unsettled'  => (string) $row->total_unsettled,
                'order_count'      => $row->order_count,
            ]);

        // Open reconciliation breaks count
        $openBreaks = \App\Models\ReconciliationItem::where('break_type', '!=', 'matched')
            ->whereNotIn('status', ['resolved'])
            ->count();

        // Failed webhook events
        $failedWebhooks = \App\Models\WebhookEvent::where('status', 'failed')->count();

        return response()->json([
            'unsettled_by_currency' => $unsettled,
            'open_reconciliation_breaks' => $openBreaks,
            'failed_webhook_events'      => $failedWebhooks,
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function formatRun(ReconciliationRun $run, bool $detailed = false): array
    {
        $base = [
            'id'             => $run->id,
            'uuid'           => $run->uuid,
            'period_date'    => $run->period_date?->toDateString(),
            'scope'          => $run->scope,
            'status'         => $run->status,
            'total_checked'  => $run->total_checked,
            'total_matched'  => $run->total_matched,
            'total_breaks'   => $run->total_breaks,
            'total_warnings' => $run->total_warnings,
            'notes'          => $run->notes,
            'started_at'     => $run->started_at?->toIso8601String(),
            'completed_at'   => $run->completed_at?->toIso8601String(),
        ];

        if ($detailed) {
            $base['items'] = $run->items->map(fn ($i) => $this->formatItem($i));
        }

        return $base;
    }

    private function formatItem(ReconciliationItem $item): array
    {
        return [
            'id'             => $item->id,
            'run_id'         => $item->reconciliation_run_id,
            'reference_type' => $item->reference_type,
            'reference_id'   => $item->reference_id,
            'break_type'     => $item->break_type,
            'status'         => $item->status,
            'expected_value' => $item->expected_value,
            'actual_value'   => $item->actual_value,
            'difference'     => $item->difference,
            'description'    => $item->description,
            'resolution_notes'=> $item->resolution_notes,
            'resolved_by'    => $item->resolved_by,
            'resolved_at'    => $item->resolved_at?->toIso8601String(),
            'created_at'     => $item->created_at?->toIso8601String(),
        ];
    }
}
