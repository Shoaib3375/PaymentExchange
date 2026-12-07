<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Monitoring\Models\MonitoringCase;
use App\Domain\Monitoring\Models\MonitoringEvaluation;
use App\Domain\Monitoring\MonitoringCaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Read-mostly admin API for the shadow risk monitoring foundation.
 *
 *   GET   /api/v1/admin/monitoring/evaluations     can:view-monitoring
 *   GET   /api/v1/admin/monitoring/cases           can:view-monitoring
 *   GET   /api/v1/admin/monitoring/cases/{id}      can:view-monitoring
 *   GET   /api/v1/admin/monitoring/dashboard       can:view-monitoring
 *   PATCH /api/v1/admin/monitoring/cases/{id}/status   can:resolve-monitoring-case
 *
 * The PATCH records a human status or decision on a monitoring case. Nothing acts on it: no order,
 * wallet, ledger, provider or account is changed. Reads work whatever the flag state so that history
 * stays reviewable. Responses carry opaque ids, hashes, codes and decimal strings only.
 */
class MonitoringController
{
    public function evaluations(Request $request): JsonResponse
    {
        $query = MonitoringEvaluation::query()->orderByDesc('evaluated_at');
        foreach (['rule_id', 'severity', 'subject_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, (string) $request->input($filter));
            }
        }
        if ($request->filled('triggered')) {
            $query->where('triggered', filter_var($request->input('triggered'), FILTER_VALIDATE_BOOLEAN));
        }

        return $this->page($query->paginate($this->perPage($request)), fn (MonitoringEvaluation $e) => [
            'id' => $e->id,
            'subject_type' => $e->subject_type,
            'subject_id' => $e->subject_id,
            'rule_id' => $e->rule_id,
            'rule_version' => $e->rule_version,
            'severity' => $e->severity,
            'triggered' => $e->triggered,
            'expected' => $e->expected,
            'actual' => $e->actual,
            'evidence' => $e->evidence,
            'explanation' => $e->explanation,
            'evaluated_at' => $e->evaluated_at?->toIso8601String(),
            'correlation_id' => $e->correlation_id,
        ]);
    }

    public function cases(Request $request): JsonResponse
    {
        $query = MonitoringCase::query()->orderByDesc('opened_at');
        foreach (['status', 'highest_severity', 'subject_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, (string) $request->input($filter));
            }
        }

        return $this->page($query->paginate($this->perPage($request)), fn (MonitoringCase $c) => $this->formatCase($c));
    }

    public function showCase(string $id): JsonResponse
    {
        $case = Str::isUuid($id) ? MonitoringCase::query()->find($id) : null;
        if ($case === null) {
            return response()->json(['message' => 'Monitoring case not found.'], 404);
        }
        $data = $this->formatCase($case, detailed: true);
        $data['evaluations'] = MonitoringEvaluation::query()
            ->where('subject_type', $case->subject_type)->where('subject_id', $case->subject_id)
            ->orderByDesc('evaluated_at')->limit(50)->get()
            ->map(fn (MonitoringEvaluation $e) => [
                'id' => $e->id, 'rule_id' => $e->rule_id, 'severity' => $e->severity, 'triggered' => $e->triggered,
                'explanation' => $e->explanation, 'evaluated_at' => $e->evaluated_at?->toIso8601String(),
            ])->all();

        return response()->json($data);
    }

    public function updateStatus(Request $request, string $id, MonitoringCaseService $service): JsonResponse
    {
        $case = Str::isUuid($id) ? MonitoringCase::query()->find($id) : null;
        if ($case === null) {
            return response()->json(['message' => 'Monitoring case not found.'], 404);
        }
        if (is_string($request->input('status'))) {
            $request->merge(['status' => strtolower(trim($request->input('status')))]);
        }
        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_keys(MonitoringCase::STATUS_TRANSITIONS))],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        // Idempotent: PATCH to the current status changes nothing and records nothing.
        if ((string) $case->status === $data['status']) {
            return response()->json(['unchanged' => true, 'status' => $case->status]);
        }
        if (! $case->canTransitionTo($data['status'])) {
            return response()->json([
                'message' => "Cannot change case status from '{$case->status}' to '{$data['status']}'.",
                'current_status' => $case->status,
                'requested' => $data['status'],
                'allowed' => MonitoringCase::allowedTransitionsFrom((string) $case->status),
            ], 422);
        }

        try {
            $result = $service->transition($case, $data['status'], $request->user()?->id, $data['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => 'A reason is required when resolving or dismissing a case.',
                'errors' => ['reason' => ['A reason is required for this status.']],
            ], 422);
        }

        return response()->json($this->formatCase($result['case']));
    }

    public function dashboard(): JsonResponse
    {
        $open = MonitoringCase::OPEN_STATUSES;
        $aging = fn (int $days) => DB::table('monitoring_cases')->whereIn('status', $open)->where('opened_at', '<', now()->subDays($days))->count();

        return response()->json([
            'enabled' => (bool) config('fintech.monitoring.enabled', false),
            'mode' => 'shadow',
            'sanctions_driver' => (string) config('fintech.monitoring.sanctions.provider', 'null'),
            'cases_by_status' => DB::table('monitoring_cases')->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'cases_by_severity' => DB::table('monitoring_cases')->selectRaw('highest_severity, COUNT(*) as n')->groupBy('highest_severity')->pluck('n', 'highest_severity')->all(),
            'triggered_by_rule' => DB::table('monitoring_evaluations')->where('triggered', true)->selectRaw('rule_id, COUNT(*) as n')->groupBy('rule_id')->pluck('n', 'rule_id')->all(),
            'triggered_by_severity' => DB::table('monitoring_evaluations')->where('triggered', true)->selectRaw('severity, COUNT(*) as n')->groupBy('severity')->pluck('n', 'severity')->all(),
            'aging' => ['over_1d' => $aging(1), 'over_7d' => $aging(7), 'over_30d' => $aging(30)],
        ]);
    }

    /** @return array<string, mixed> */
    private function formatCase(MonitoringCase $c, bool $detailed = false): array
    {
        $data = [
            'id' => $c->id,
            'subject_type' => $c->subject_type,
            'subject_id' => $c->subject_id,
            'highest_severity' => $c->highest_severity,
            'status' => $c->status,
            'rule_ids' => $c->rule_ids,
            'provider_id' => $c->provider_id,
            'opened_at' => $c->opened_at?->toIso8601String(),
            'sla_due_at' => $c->sla_due_at?->toIso8601String(),
            'assignee_id' => $c->assignee_id,
            'decision' => $c->decision,
            'decision_reason' => $c->decision_reason,
            'decided_by' => $c->decided_by,
            'decided_at' => $c->decided_at?->toIso8601String(),
        ];
        if ($detailed) {
            $data['evidence'] = $c->evidence;
        }

        return $data;
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->input('per_page', 25)));
    }

    private function page($paginated, \Closure $map): JsonResponse
    {
        return response()->json([
            'data' => $paginated->getCollection()->map($map)->values()->all(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'total' => $paginated->total(),
                'per_page' => $paginated->perPage(),
            ],
        ]);
    }
}
