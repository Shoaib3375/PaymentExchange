<?php

namespace App\Http\Controllers\Api\Admin;

use App\Models\JurisdictionRule;
use App\Models\RiskCase;
use App\Models\ScreeningResult;
use App\Services\JurisdictionService;
use App\Services\ScreeningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin compliance management:
 *   - Jurisdiction rules (CRUD)
 *   - Risk cases (list, review, assign, resolve)
 *   - Screening results (view)
 *   - Manual sanctions screening
 */
class ComplianceController
{
    public function __construct(
        private readonly JurisdictionService $jurisdictionService,
        private readonly ScreeningService $screeningService,
    ) {}

    // ── Jurisdiction rules ────────────────────────────────────────────────────

    /** GET /v1/admin/compliance/jurisdiction-rules */
    public function indexRules(Request $request): JsonResponse
    {
        $rules = JurisdictionRule::orderBy('country_code')
            ->when($request->filled('country_code'), fn ($q) => $q->where('country_code', strtoupper($request->string('country_code'))))
            ->when($request->filled('allowed'), fn ($q) => $q->where('allowed', $request->boolean('allowed')))
            ->paginate(100);

        return response()->json([
            'data' => $rules->items(),
            'meta' => ['current_page' => $rules->currentPage(), 'last_page' => $rules->lastPage(), 'total' => $rules->total()],
        ]);
    }

    /** POST /v1/admin/compliance/jurisdiction-rules */
    public function storeRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country_code'           => ['required', 'string', 'max:2'],
            'customer_type'          => ['string', Rule::in(['individual', 'business', '*'])],
            'product'                => ['string', Rule::in(['exchange', 'deposit', 'withdrawal', '*'])],
            'asset_code'             => ['string', 'max:20'],
            'allowed'                => ['required', 'boolean'],
            'kyc_level_required'     => ['integer', 'min:0', 'max:3'],
            'daily_limit'            => ['nullable', 'numeric', 'min:0'],
            'monthly_limit'          => ['nullable', 'numeric', 'min:0'],
            'per_transaction_limit'  => ['nullable', 'numeric', 'min:0'],
            'manual_review_required' => ['boolean'],
            'reason'                 => ['nullable', 'string', 'max:500'],
        ]);

        $rule = $this->jurisdictionService->upsertRule($data);

        return response()->json($rule, 201);
    }

    /** PATCH /v1/admin/compliance/jurisdiction-rules/{rule} */
    public function updateRule(Request $request, JurisdictionRule $jurisdictionRule): JsonResponse
    {
        $data = $request->validate([
            'allowed'                => ['boolean'],
            'kyc_level_required'     => ['integer', 'min:0', 'max:3'],
            'daily_limit'            => ['nullable', 'numeric', 'min:0'],
            'monthly_limit'          => ['nullable', 'numeric', 'min:0'],
            'per_transaction_limit'  => ['nullable', 'numeric', 'min:0'],
            'manual_review_required' => ['boolean'],
            'reason'                 => ['nullable', 'string', 'max:500'],
            'active'                 => ['boolean'],
        ]);

        $jurisdictionRule->update($data);
        $this->jurisdictionService->flushCache();

        return response()->json($jurisdictionRule->fresh());
    }

    // ── Risk cases ────────────────────────────────────────────────────────────

    /** GET /v1/admin/compliance/risk-cases */
    public function indexCases(Request $request): JsonResponse
    {
        $query = RiskCase::with(['user', 'order', 'reviewer'])->latest();

        if ($request->filled('status'))   $query->where('status', $request->string('status'));
        if ($request->filled('severity')) $query->where('severity', $request->string('severity'));
        if ($request->filled('user_id'))  $query->where('user_id', $request->integer('user_id'));

        $cases = $query->paginate(50);

        return response()->json([
            'data' => $cases->map(fn ($c) => $this->formatCase($c)),
            'meta' => ['current_page' => $cases->currentPage(), 'last_page' => $cases->lastPage(), 'total' => $cases->total()],
        ]);
    }

    /** GET /v1/admin/compliance/risk-cases/{case} */
    public function showCase(RiskCase $riskCase): JsonResponse
    {
        $riskCase->load(['user', 'order', 'reviewer', 'screeningResults']);
        return response()->json($this->formatCase($riskCase, detailed: true));
    }

    /** PATCH /v1/admin/compliance/risk-cases/{case} */
    public function updateCase(Request $request, RiskCase $riskCase): JsonResponse
    {
        $data = $request->validate([
            'status'      => ['required', Rule::in(['open', 'investigating', 'customer_contacted', 'escalated', 'cleared', 'rejected'])],
            'notes'       => ['nullable', 'string', 'max:2000'],
            'reviewer_id' => ['nullable', 'exists:users,id'],
        ]);

        if (in_array($data['status'], ['cleared', 'rejected'], true)) {
            $data['resolved_at'] = now();
        }

        $data['reviewer_id'] = $data['reviewer_id'] ?? $request->user()->id;

        $riskCase->update($data);

        return response()->json($this->formatCase($riskCase->fresh()->load(['user', 'order', 'reviewer'])));
    }

    // ── Screening results ─────────────────────────────────────────────────────

    /** GET /v1/admin/compliance/screening-results */
    public function indexScreening(Request $request): JsonResponse
    {
        $query = ScreeningResult::latest('screened_at');

        if ($request->filled('result'))       $query->where('result', $request->string('result'));
        if ($request->filled('check_type'))   $query->where('check_type', $request->string('check_type'));
        if ($request->filled('subject_type')) $query->where('subject_type', $request->string('subject_type'));
        if ($request->filled('subject_id'))   $query->where('subject_id', $request->integer('subject_id'));

        $results = $query->paginate(50);

        return response()->json([
            'data' => $results->items(),
            'meta' => ['current_page' => $results->currentPage(), 'last_page' => $results->lastPage(), 'total' => $results->total()],
        ]);
    }

    /** POST /v1/admin/compliance/screen-user/{user} */
    public function screenUser(Request $request, \App\Models\User $user): JsonResponse
    {
        $result = $this->screeningService->screenUserSanctions($user);

        return response()->json([
            'result'     => $result->result,
            'risk_score' => $result->risk_score,
            'check_type' => $result->check_type,
            'screened_at'=> $result->screened_at?->toIso8601String(),
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function formatCase(RiskCase $case, bool $detailed = false): array
    {
        $base = [
            'id'          => $case->id,
            'uuid'        => $case->uuid,
            'user_id'     => $case->user_id,
            'user_email'  => $case->user?->email,
            'order_id'    => $case->order_id,
            'reason'      => $case->reason,
            'severity'    => $case->severity,
            'status'      => $case->status,
            'reviewer'    => $case->reviewer?->email,
            'notes'       => $case->notes,
            'resolved_at' => $case->resolved_at?->toIso8601String(),
            'created_at'  => $case->created_at?->toIso8601String(),
        ];

        if ($detailed) {
            $base['screening_results'] = $case->screeningResults?->map(fn ($r) => [
                'check_type'  => $r->check_type,
                'result'      => $r->result,
                'risk_score'  => $r->risk_score,
                'screened_at' => $r->screened_at?->toIso8601String(),
            ]);
        }

        return $base;
    }
}
