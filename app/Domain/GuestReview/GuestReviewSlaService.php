<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use App\Domain\GuestReview\Models\GuestReviewCase;
use App\Models\OutboxEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SLA status of guest review cases. Targets come from config and are the owner's PROPOSED initial values
 * (initial review 60 minutes, resolution 24 hours).
 *
 * Reporting only. A breach emits ONE outbox event (guest_review.sla_breached) per case and SLA type and a log line.
 * It never cancels, refunds, escalates or otherwise changes a case or an order: escalation is a human action.
 */
final class GuestReviewSlaService
{
    public const OK = 'ok';

    public const AT_RISK = 'at_risk';

    public const BREACHED = 'breached';

    public const NOT_APPLICABLE = 'not_applicable';

    /** @return array{initial_review: string, resolution: string} */
    public function status(GuestReviewCase $case, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $terminal = GuestReviewTransitionMap::isTerminal((string) $case->state);

        return [
            'initial_review' => ($terminal || $case->first_reviewed_at !== null)
                ? self::NOT_APPLICABLE
                : $this->classify($case->opened_at, $case->initial_review_due_at, $now),
            'resolution' => $terminal ? self::NOT_APPLICABLE : $this->classify($case->opened_at, $case->resolution_due_at, $now),
        ];
    }

    private function classify(CarbonInterface $opened, CarbonInterface $due, CarbonInterface $now): string
    {
        if ($now->greaterThan($due)) {
            return self::BREACHED;
        }
        $ratio = (float) config('fintech.guest.manual_review.sla_at_risk_ratio', 0.8);
        $window = $opened->diffInSeconds($due, true);
        if ($now->greaterThanOrEqualTo($opened->copy()->addSeconds((int) floor($window * $ratio)))) {
            return self::AT_RISK;
        }

        return self::OK;
    }

    /** @return Collection<int, GuestReviewCase> cases that are not terminal */
    public function openCases(): Collection
    {
        return GuestReviewCase::query()->whereNull('resolved_at')
            ->whereNotIn('state', GuestReviewTransitionMap::TERMINAL)
            ->orderBy('opened_at')->get();
    }

    /**
     * Cases approaching (at_risk) or past (breached) an SLA.
     *
     * @return list<array{case: GuestReviewCase, sla_type: string, status: string, due_at: CarbonInterface}>
     */
    public function flagged(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $out = [];
        foreach ($this->openCases() as $case) {
            $s = $this->status($case, $now);
            foreach (['initial_review' => $case->initial_review_due_at, 'resolution' => $case->resolution_due_at] as $type => $due) {
                if (in_array($s[$type], [self::AT_RISK, self::BREACHED], true)) {
                    $out[] = ['case' => $case, 'sla_type' => $type, 'status' => $s[$type], 'due_at' => $due];
                }
            }
        }

        return $out;
    }

    /**
     * Emit guest_review.sla_breached once per (case, SLA type). Safe to run repeatedly and concurrently
     * (unique marker row). Returns the number of events emitted by this call.
     */
    public function emitBreaches(?CarbonInterface $now = null): int
    {
        $emitted = 0;
        foreach ($this->flagged($now) as $f) {
            if ($f['status'] !== self::BREACHED) {
                continue;
            }
            $case = $f['case'];
            $emitted += DB::transaction(function () use ($case, $f): int {
                $inserted = DB::table('guest_review_sla_markers')->insertOrIgnore([
                    'case_id' => $case->id, 'sla_type' => $f['sla_type'], 'emitted_at' => now(),
                ]);
                if ($inserted === 0) {
                    return 0;
                }

                $this->outbox($case, $f['sla_type'], $f['due_at']);
                app(GuestReviewAuditWriter::class)->write(
                    'sla.breached', $case->order_uuid, null, 'system', $case->id, (string) $case->state, null, strtoupper($f['sla_type']),
                    ['sla_type' => $f['sla_type'], 'due_at' => $f['due_at']->toIso8601String()],
                );
                Log::warning('guest review SLA breached', ['order_uuid' => $case->order_uuid, 'sla_type' => $f['sla_type'], 'state' => $case->state]);

                return 1;
            });
        }

        return $emitted;
    }

    private function outbox(GuestReviewCase $case, string $slaType, CarbonInterface $dueAt): void
    {
        $type = 'guest_review.sla_breached';
        OutboxEvent::create([
            'event_id' => (string) Str::uuid(),
            'event_type' => $type,
            'aggregate_type' => 'guest_review_case',
            'aggregate_id' => (string) $case->uuid,
            'schema_version' => '1.0',
            'payload' => [
                'event_id' => (string) Str::uuid(),
                'event_type' => $type,
                'event_version' => '1.0',
                'occurred_at' => now()->toIso8601ZuluString(),
                'producer' => 'agio-paymentexchange',
                'correlation_id' => (string) Str::uuid(),
                'causation_id' => null,
                'entity' => ['type' => 'guest_review_case', 'id' => (string) $case->uuid],
                'data' => [
                    'case_id' => (string) $case->uuid,
                    'order_reference' => (string) $case->order_uuid,
                    'sla_type' => $slaType,
                    'state' => (string) $case->state,
                    'due_at' => $dueAt->toIso8601String(),
                ],
            ],
        ]);
    }
}
