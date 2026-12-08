<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use App\Domain\GuestReview\Models\GuestReviewCase;
use Illuminate\Support\Facades\DB;

/**
 * Admin API shape of a guest review case. Order uuid reference, ids, roles, codes and decimal strings only.
 * Never the destination address or its hash (last 4 characters only), never guest data.
 */
final class GuestReviewCasePresenter
{
    public function __construct(private readonly GuestReviewSlaService $sla) {}

    /** @return array<string, mixed> */
    public function format(GuestReviewCase $c, bool $detailed = false): array
    {
        $iso = fn ($d) => $d?->toIso8601String();
        $data = [
            'id' => $c->uuid,
            'order_reference' => $c->order_uuid,
            'state' => $c->state,
            'reason_code' => $c->reason_code,
            'opened_at' => $iso($c->opened_at),
            'initial_review_due_at' => $iso($c->initial_review_due_at),
            'resolution_due_at' => $iso($c->resolution_due_at),
            'first_reviewed_at' => $iso($c->first_reviewed_at),
            'resolved_at' => $iso($c->resolved_at),
            'sla' => $this->sla->status($c),
            'reviewer' => ['id' => $c->reviewer_id, 'role' => $c->reviewer_role],
            'escalation' => [
                'by_id' => $c->escalated_by_id, 'by_role' => $c->escalated_by_role,
                'at' => $iso($c->escalated_at), 'reason_code' => $c->escalation_reason_code,
            ],
            'compliance' => [
                'decider_id' => $c->compliance_decider_id, 'decider_role' => $c->compliance_decider_role,
                'decision' => $c->compliance_decision, 'decision_code' => $c->compliance_decision_code,
                'decided_at' => $iso($c->compliance_decided_at),
                // External reporting is a human-run procedure defined by legal counsel. The system records ownership only.
                'external_report_owner_id' => $c->external_report_owner_id,
            ],
            'refund' => $c->refund_amount === null ? null : [
                'asset' => $c->refund_asset, 'network' => $c->refund_network,
                'amount' => GuestManualReviewWorkflowService::dec((string) $c->refund_amount),
                'reason_code' => $c->refund_reason_code,
                'destination_last4' => $c->refund_destination_last4,
                'recommended_by_id' => $c->refund_recommended_by_id, 'recommended_at' => $iso($c->refund_recommended_at),
                'decided_by_id' => $c->refund_approver_id, 'decision_code' => $c->refund_decision_code, 'decided_at' => $iso($c->refund_decided_at),
                'recorded_by_id' => $c->refund_recorded_by_id, 'external_tx_ref' => $c->refund_external_tx_ref,
                'executed_amount' => GuestManualReviewWorkflowService::dec($c->refund_executed_amount === null ? null : (string) $c->refund_executed_amount),
                'recorded_at' => $iso($c->refund_recorded_at),
            ],
            'reconciliation_case_id' => $c->reconciliation_case_uuid,
            'monitoring_case_ref' => $c->monitoring_case_ref,
        ];

        if ($detailed) {
            $data['transitions'] = DB::table('guest_review_transitions')->where('case_id', $c->id)->orderBy('id')->get()
                ->map(fn ($t) => [
                    'from' => $t->from_state, 'to' => $t->to_state, 'action' => $t->action,
                    'actor_id' => $t->actor_id, 'actor_role' => $t->actor_role,
                    'reason_code' => $t->reason_code, 'note' => $t->note, 'at' => $t->created_at,
                ])->all();
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function dashboard(): array
    {
        $byState = DB::table('guest_review_cases')->selectRaw('state, COUNT(*) AS n')->groupBy('state')->pluck('n', 'state')
            ->map(fn ($n) => (int) $n)->all();

        $count = ['initial_review' => ['at_risk' => 0, 'breached' => 0], 'resolution' => ['at_risk' => 0, 'breached' => 0]];
        foreach ($this->sla->flagged() as $f) {
            $count[$f['sla_type']][$f['status']]++;
        }

        $open = $this->sla->openCases();
        $ages = $open->map(fn (GuestReviewCase $c) => (int) $c->opened_at->diffInMinutes(now(), true));

        return [
            'by_state' => $byState,
            'open_cases' => $open->count(),
            'sla' => $count,
            'ages_minutes' => [
                'oldest' => $ages->max() ?? 0,
                'average' => $ages->isEmpty() ? 0 : (int) round($ages->avg()),
            ],
            'targets_minutes' => [
                'initial_review' => (int) config('fintech.guest.manual_review.sla.initial_review_minutes'),
                'resolution' => (int) config('fintech.guest.manual_review.sla.resolution_minutes'),
                'proposed_by_owner' => true,
            ],
        ];
    }
}
