<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use App\Domain\Monitoring\Models\MonitoringCase;
use App\Models\OutboxEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Opens, joins and moves monitoring cases. Writes monitoring_cases, monitoring_audit_entries and (for
 * non-guest subjects only) shadow outbox rows. It never touches an order, wallet, ledger, hold or provider.
 * Human decisions are only recorded; nothing acts on them.
 */
final class MonitoringCaseService
{
    private const MAX_EVIDENCE = 50;

    public function __construct(private readonly MonitoringAuditWriter $audit) {}

    /** @param  list<RuleResult>  $results  newly recorded, triggered results */
    public function openOrJoin(MonitoringEvent $event, array $results, ?string $correlationId = null): ?MonitoringCase
    {
        $results = array_values(array_filter($results, fn (RuleResult $r) => $r->triggered));
        if ($results === []) {
            return null;
        }

        $highest = 'low';
        $ruleIds = [];
        $evidence = [];
        foreach ($results as $r) {
            $highest = SeverityMapper::max($highest, $r->severity);
            $ruleIds[] = $r->ruleId;
            foreach ($r->evidence as $e) {
                $evidence[] = $e + ['rule_id' => $r->ruleId];
            }
        }
        $ruleIds = array_values(array_unique($ruleIds));

        $existing = $this->openCase($event);
        if ($existing === null) {
            $threshold = config('fintech.monitoring.cases.open_at_severity', 'high');
            $threshold = is_string($threshold) && SeverityMapper::isValid($threshold) ? $threshold : 'high';
            if (! SeverityMapper::atLeast($highest, $threshold)) {
                return null;
            }

            return $this->open($event, $highest, $ruleIds, $evidence, $correlationId);
        }

        return $this->join($existing, $highest, $ruleIds, $evidence, $correlationId);
    }

    /**
     * @return array{changed: bool, case: MonitoringCase}
     *
     * @throws InvalidArgumentException when the edge is not allowed or a decision reason is missing
     */
    public function transition(MonitoringCase $case, string $target, ?int $actorId, ?string $reason): array
    {
        $target = strtolower(trim($target));
        if ((string) $case->status === $target) {
            return ['changed' => false, 'case' => $case];
        }
        if (! $case->canTransitionTo($target)) {
            throw new InvalidArgumentException('transition_not_allowed');
        }
        $reason = $reason === null ? null : trim($reason);
        $isDecision = in_array($target, MonitoringCase::DECISION_STATUSES, true);
        if ($isDecision && ($reason === null || $reason === '')) {
            throw new InvalidArgumentException('decision_reason_required');
        }

        $before = ['status' => (string) $case->status];
        DB::transaction(function () use ($case, $target, $actorId, $reason, $isDecision, $before): void {
            $updates = ['status' => $target, 'updated_at' => now()];
            if ($isDecision) {
                $updates += ['decision' => $target, 'decision_reason' => $reason, 'decided_by' => $actorId, 'decided_at' => now()];
            }
            DB::table('monitoring_cases')->where('id', $case->id)->update($updates);
            $this->audit->write(
                $isDecision ? 'case.decision_recorded' : ($target === MonitoringCase::STATUS_ESCALATED ? 'case.escalated' : 'case.status_changed'),
                'monitoring_case', (string) $case->id, $actorId, 'admin',
                $before, ['status' => $target], $reason,
            );
            if ($target === MonitoringCase::STATUS_ESCALATED && ! $case->is_guest) {
                $this->emit('monitoring.case.escalated', $case, ['status' => $target]);
            }
        });

        return ['changed' => true, 'case' => $case->fresh()];
    }

    private function openCase(MonitoringEvent $event): ?MonitoringCase
    {
        return MonitoringCase::query()
            ->where('subject_type', $event->subjectType)->where('subject_id', $event->subjectId)
            ->whereIn('status', MonitoringCase::OPEN_STATUSES)->first();
    }

    /**
     * @param  list<string>  $ruleIds
     * @param  list<array<string, string>>  $evidence
     */
    private function open(MonitoringEvent $event, string $severity, array $ruleIds, array $evidence, ?string $correlationId): ?MonitoringCase
    {
        $id = (string) Str::uuid();
        $slaHours = config("fintech.monitoring.cases.sla_hours.{$severity}");
        $inserted = DB::table('monitoring_cases')->insertOrIgnore([
            'id' => $id,
            'subject_type' => $event->subjectType,
            'subject_id' => $event->subjectId,
            'is_guest' => $event->isGuest,
            'highest_severity' => $severity,
            'status' => MonitoringCase::STATUS_OPEN,
            'rule_ids' => json_encode($ruleIds),
            'evidence' => json_encode(array_slice($evidence, 0, self::MAX_EVIDENCE)),
            'provider_id' => $event->providerId,
            'opened_at' => now(),
            'sla_due_at' => is_numeric($slaHours) ? now()->addHours((int) $slaHours) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            // A concurrent evaluation opened it first: join that one.
            $existing = $this->openCase($event);

            return $existing === null ? null : $this->join($existing, $severity, $ruleIds, $evidence, $correlationId);
        }

        $case = MonitoringCase::query()->find($id);
        $this->audit->write('case.opened', 'monitoring_case', $id, null, 'system', null,
            ['status' => 'open', 'severity' => $severity, 'rule_ids' => $ruleIds, 'subject_type' => $event->subjectType, 'subject_id' => $event->subjectId],
            null, $correlationId);
        if (! $event->isGuest) {
            $this->emit('monitoring.case.opened', $case, ['severity' => $severity, 'rule_ids' => $ruleIds]);
        }

        return $case;
    }

    /**
     * @param  list<string>  $ruleIds
     * @param  list<array<string, string>>  $evidence
     */
    private function join(MonitoringCase $case, string $severity, array $ruleIds, array $evidence, ?string $correlationId): MonitoringCase
    {
        $mergedRules = array_values(array_unique(array_merge((array) $case->rule_ids, $ruleIds)));
        $mergedEvidence = array_slice(array_merge((array) $case->evidence, $evidence), 0, self::MAX_EVIDENCE);
        $highest = SeverityMapper::max((string) $case->highest_severity, $severity);

        if ($mergedRules === (array) $case->rule_ids && $highest === (string) $case->highest_severity) {
            return $case;
        }

        DB::table('monitoring_cases')->where('id', $case->id)->update([
            'highest_severity' => $highest,
            'rule_ids' => json_encode($mergedRules),
            'evidence' => json_encode($mergedEvidence),
            'updated_at' => now(),
        ]);
        $this->audit->write('case.joined', 'monitoring_case', (string) $case->id, null, 'system',
            ['severity' => (string) $case->highest_severity, 'rule_ids' => (array) $case->rule_ids],
            ['severity' => $highest, 'rule_ids' => $mergedRules], null, $correlationId);

        return $case->fresh();
    }

    /** @param  array<string, mixed>  $data */
    private function emit(string $type, MonitoringCase $case, array $data): void
    {
        OutboxEvent::create([
            'event_id' => (string) Str::uuid(),
            'event_type' => $type,
            'aggregate_type' => 'monitoring_case',
            'aggregate_id' => (string) $case->id,
            'schema_version' => '1.0',
            'payload' => [
                'event_id' => (string) Str::uuid(),
                'event_type' => $type,
                'event_version' => '1.0',
                'occurred_at' => now()->toIso8601ZuluString(),
                'producer' => 'agio-paymentexchange',
                'correlation_id' => (string) Str::uuid(),
                'causation_id' => null,
                'entity' => ['type' => 'monitoring_case', 'id' => (string) $case->id],
                'data' => ['case_id' => (string) $case->id, 'subject_type' => (string) $case->subject_type, 'subject_id' => (string) $case->subject_id] + $data,
            ],
        ]);
    }
}
