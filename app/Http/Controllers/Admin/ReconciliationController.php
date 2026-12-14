<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Exceptions\ReconciliationDisabledException;
use App\Models\ReconciliationCase;
use App\Support\Reconciliation\CaseEvidence;
use App\Models\ReconciliationRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * FE-M08 — ReconciliationController (Admin)
 *
 * Implements 6 endpoints for the M08 reconciliation admin API:
 *
 *   GET    /api/admin/reconciliation/runs
 *   GET    /api/admin/reconciliation/runs/{id}
 *   GET    /api/admin/reconciliation/runs/{id}/cases
 *   GET    /api/admin/reconciliation/cases/{caseId}
 *   PATCH  /api/admin/reconciliation/cases/{caseId}/status
 *   GET    /api/admin/reconciliation/dashboard
 *
 * All endpoints check config('fintech.reconciliation.enabled') and return 503 when disabled.
 * Gate::authorize('can:reconcile') is stubbed to always allow (documented as requiring real auth in FE-M09).
 */
class ReconciliationController
{
    // ── Feature flag guard ────────────────────────────────────────────────────

    private function guardEnabled(): ?JsonResponse
    {
        if (! config('fintech.reconciliation.enabled', false)) {
            return response()->json([
                'message' => 'Financial reconciliation is disabled.',
                'hint'    => 'Set FINTECH_RECONCILIATION_ENABLED=true to enable.',
            ], 503);
        }

        return null;
    }

    // ── a) GET /api/admin/reconciliation/runs ─────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        if ($disabled = $this->guardEnabled()) {
            return $disabled;
        }

        $query = ReconciliationRun::query()->latest('started_at');

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('period_from')) {
            $query->where('period_from', '>=', Carbon::parse($request->string('period_from')));
        }

        if ($request->filled('period_to')) {
            $query->where('period_to', '<=', Carbon::parse($request->string('period_to')));
        }

        $paginated = $query->paginate(15);

        return response()->json([
            'data' => $paginated->map(fn ($r) => $this->formatRun($r)),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'total'        => $paginated->total(),
                'per_page'     => $paginated->perPage(),
            ],
        ]);
    }

    // ── b) GET /api/admin/reconciliation/runs/{id} ────────────────────────────

    public function show(int|string $id): JsonResponse
    {
        if ($disabled = $this->guardEnabled()) {
            return $disabled;
        }

        $run = ReconciliationRun::find($id);

        if (! $run) {
            return response()->json(['message' => 'Reconciliation run not found.'], 404);
        }

        // Case summary counts grouped by case_type, severity, status
        $caseSummary = DB::table('reconciliation_cases')
            ->where('reconciliation_run_id', $run->id)
            ->selectRaw('case_type, severity, status, COUNT(*) as count')
            ->groupBy('case_type', 'severity', 'status')
            ->get()
            ->groupBy('case_type')
            ->map(fn ($rows) => $rows->map(fn ($r) => [
                'severity' => $r->severity,
                'status'   => $r->status,
                'count'    => $r->count,
            ])->values()->all())
            ->all();

        return response()->json(array_merge($this->formatRun($run), [
            'case_summary' => $caseSummary,
        ]));
    }

    // ── c) GET /api/admin/reconciliation/runs/{id}/cases ─────────────────────

    public function cases(Request $request, int|string $id): JsonResponse
    {
        if ($disabled = $this->guardEnabled()) {
            return $disabled;
        }

        $run = ReconciliationRun::find($id);

        if (! $run) {
            return response()->json(['message' => 'Reconciliation run not found.'], 404);
        }

        $query = ReconciliationCase::where('reconciliation_run_id', $run->id)
            ->latest('id');

        if ($request->filled('case_type')) {
            $query->where('case_type', $request->string('case_type'));
        }

        if ($request->filled('severity')) {
            $query->where('severity', $request->string('severity'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $paginated = $query->paginate(15);

        return response()->json([
            'data' => $paginated->map(fn ($c) => $this->formatCase($c)),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'total'        => $paginated->total(),
                'per_page'     => $paginated->perPage(),
            ],
        ]);
    }

    // ── d) GET /api/admin/reconciliation/cases/{id} ───────────────────────────

    public function showCase(int|string $caseId): JsonResponse
    {
        if ($disabled = $this->guardEnabled()) {
            return $disabled;
        }

        $case = ReconciliationCase::find($caseId);

        if (! $case) {
            return response()->json(['message' => 'Reconciliation case not found.'], 404);
        }

        return response()->json($this->formatCase($case, detailed: true));
    }

    // ── e) PATCH /api/admin/reconciliation/cases/{id}/status ─────────────────

    public function updateCaseStatus(Request $request, int|string $caseId): JsonResponse
    {
        if ($disabled = $this->guardEnabled()) {
            return $disabled;
        }

        // Stub gate: always allows. FE-M09 will add real permission enforcement.
        // Gate::authorize('can:reconcile');

        $case = ReconciliationCase::find($caseId);

        if (! $case) {
            return response()->json(['message' => 'Reconciliation case not found.'], 404);
        }

        // Case-insensitive input, lowercase storage.
        if (is_string($request->input('status'))) {
            $request->merge(['status' => strtolower(trim($request->input('status')))]);
        }

        $data = $request->validate([
            'status' => ['required', 'string', 'in:' . implode(',', array_keys(ReconciliationCase::STATUS_TRANSITIONS))],
            'notes'  => ['nullable', 'string', 'max:2000'],
        ]);

        $newStatus = $data['status'];
        $notes     = $data['notes'] ?? null;

        // Phase 2B-3 (O6): decided on the locked row; the status change and its
        // reconciliation_case.status_changed audit row (audit on only) commit together.
        $response = DB::transaction(function () use ($case, $newStatus, $notes, $request): ?JsonResponse {
            $case = ReconciliationCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            // Idempotent: PATCH to the current status changes nothing and emits nothing.
            if (strtolower((string) $case->status) === $newStatus) {
                return response()->json(['unchanged' => true, 'status' => $case->status]);
            }

            if (! $case->canTransitionTo($newStatus)) {
                $allowed = ReconciliationCase::allowedTransitionsFrom((string) $case->status);

                return response()->json([
                    'message'        => "Cannot change case status from '{$case->status}' to '{$newStatus}'.",
                    'current_status' => $case->status,
                    'requested'      => $newStatus,
                    'allowed'        => $allowed,
                ], 422);
            }

            $updates = ['status' => $newStatus];

            if (! empty($notes)) {
                $updates['resolution'] = $notes;
            }

            if ($newStatus === ReconciliationCase::STATUS_RESOLVED) {
                $updates['resolved_at'] = now();
                $updates['resolved_by'] = $request->user()?->id;
            }

            if ($newStatus === ReconciliationCase::STATUS_ESCALATED) {
                $updates['escalated_at'] = now();
            }

            $before = (string) $case->status;
            $case->update($updates);

            if (config('fintech.audit.enabled', false)) {
                app(FinancialAuditWriter::class)->write(new FinancialAuditEntry(
                    action:        'reconciliation_case.status_changed',
                    entityType:    'reconciliation_case',
                    entityId:      (string) $case->id,
                    actorId:       $request->user()?->id,
                    actorType:     $request->user() !== null ? 'admin' : 'system',
                    beforeState:   ['status' => $before],
                    afterState:    ['status' => $newStatus, 'case_type' => (string) $case->case_type, 'notes_recorded' => ! empty($notes)],
                    requestId:     AuditContext::requestId(),
                    correlationId: AuditContext::correlationId(),
                    streamId:      'reconciliation:'.now()->format('Y-m'),
                ));
            }

            return null;
        });

        return $response ?? response()->json($this->formatCase($case->fresh()));
    }

    // ── f) GET /api/admin/reconciliation/dashboard ────────────────────────────

    public function dashboard(): JsonResponse
    {
        if ($disabled = $this->guardEnabled()) {
            return $disabled;
        }

        // Counts by status
        $byStatus = DB::table('reconciliation_cases')
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->all();

        // Counts by severity
        $bySeverity = DB::table('reconciliation_cases')
            ->selectRaw('severity, COUNT(*) as count')
            ->groupBy('severity')
            ->pluck('count', 'severity')
            ->all();

        // Aging buckets: open + investigating cases
        $openStatuses = ['open', 'investigating', 'action_required', 'INVESTIGATING', 'AWAITING_PROVIDER', 'AWAITING_APPROVAL', 'awaiting_provider', 'awaiting_approval', 'escalated'];

        $aging = [
            'over_1d'  => DB::table('reconciliation_cases')
                ->whereIn('status', $openStatuses)
                ->where('created_at', '<', now()->subDay())
                ->count(),
            'over_7d'  => DB::table('reconciliation_cases')
                ->whereIn('status', $openStatuses)
                ->where('created_at', '<', now()->subDays(7))
                ->count(),
            'over_30d' => DB::table('reconciliation_cases')
                ->whereIn('status', $openStatuses)
                ->where('created_at', '<', now()->subDays(30))
                ->count(),
        ];

        // Outstanding discrepancy: SUM(difference_amount) grouped by asset_code
        // for OPEN + INVESTIGATING cases
        $outstanding = DB::table('reconciliation_cases')
            ->whereIn('status', $openStatuses)
            ->whereNotNull('asset_code')
            ->whereNotNull('difference_amount')
            ->selectRaw('asset_code, SUM(ABS(difference_amount)) as total_outstanding')
            ->groupBy('asset_code')
            ->get()
            ->map(fn ($r) => [
                'asset_code'  => $r->asset_code,
                'outstanding' => (string) $r->total_outstanding,
            ])
            ->values()
            ->all();

        return response()->json([
            'by_status'              => $byStatus,
            'by_severity'            => $bySeverity,
            'aging'                  => $aging,
            'outstanding_discrepancy' => $outstanding,
        ]);
    }

    // ── Formatters ────────────────────────────────────────────────────────────

    private function formatRun(ReconciliationRun $run): array
    {
        return [
            'id'               => $run->id,
            'uuid'             => $run->uuid,
            'type'             => $run->type,
            'scope'            => $run->scope,
            'status'           => $run->status,
            'period_from'      => $run->period_from?->toIso8601String(),
            'period_to'        => $run->period_to?->toIso8601String(),
            'records_fetched'  => $run->records_fetched ?? 0,
            'records_matched'  => $run->records_matched ?? 0,
            'records_unmatched' => $run->records_unmatched ?? 0,
            'total_checked'    => $run->total_checked ?? 0,
            'total_matched'    => $run->total_matched ?? 0,
            'total_breaks'     => $run->total_breaks ?? 0,
            'is_dry_run'       => (bool) ($run->is_dry_run ?? false),
            'initiated_by'     => $run->initiated_by,
            'started_at'       => $run->started_at?->toIso8601String(),
            'completed_at'     => $run->completed_at?->toIso8601String(),
        ];
    }

    private function formatCase(ReconciliationCase $case, bool $detailed = false): array
    {
        $data = [
            'id'           => $case->id,
            'uuid'         => $case->uuid,
            'case_type'    => $case->case_type,
            'severity'     => $case->severity,
            'status'       => $case->status,
            'asset_code'   => $case->asset_code ?? null,
            'amount_a'     => $case->amount_a ? (string) $case->amount_a : null,
            'amount_b'     => $case->amount_b ? (string) $case->amount_b : null,
            'difference_amount' => $case->difference_amount ? (string) $case->difference_amount : null,
            'description'  => $case->description,
            'owner_id'     => $case->owner_id ?? null,
            'sla_due_at'   => $case->sla_due_at?->toIso8601String(),
            'resolved_at'  => $case->resolved_at?->toIso8601String(),
            'escalated_at' => isset($case->escalated_at) ? $case->escalated_at?->toIso8601String() : null,
            'created_at'   => $case->created_at?->toIso8601String(),
        ];

        if ($detailed) {
            // Tolerant of legacy (double-encoded list) and current rows; `evidence` keeps the
            // original list shape, `severity_normalization` is an additive sibling field.
            $evidence = CaseEvidence::normalize($case->evidence);
            $data['evidence'] = $evidence['evidence'];
            $data['severity_normalization'] = $evidence['severity_normalization'];
            $data['internal_ref'] = $case->internal_ref ?? null;
            $data['external_ref'] = $case->external_ref ?? null;
            $data['root_cause']   = $case->root_cause ?? null;
            $data['resolution']   = $case->resolution ?? null;
        }

        return $data;
    }
}
