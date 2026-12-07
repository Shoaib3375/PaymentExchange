<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the enabled rules for one event and records the results. Shadow only.
 *
 * It writes monitoring_evaluations, monitoring_cases and monitoring_audit_entries (and shadow outbox rows
 * for non-guest case events) and nothing else. It never changes an order, wallet, ledger or hold and never
 * calls a provider. A rule that throws is logged, counted and skipped; it cannot affect other rules or the caller.
 * Re-evaluating the same subject and window bucket creates no duplicate evaluation or case.
 */
final class MonitoringEvaluator
{
    public const FAILURE_COUNTER = 'monitoring:rule_failures';

    public function __construct(
        private readonly RuleRegistry $registry,
        private readonly MonitoringCaseService $cases,
        private readonly MonitoringAuditWriter $audit,
    ) {}

    /** @return list<RuleResult> results newly written by this call */
    public function evaluate(MonitoringEvent $event, ?string $correlationId = null): array
    {
        if (! MonitoringConfig::enabled()) {
            return [];
        }
        MonitoringConfig::mode();
        $correlationId ??= (string) Str::uuid();
        $window = (string) intdiv(time(), MonitoringConfig::windowSeconds());
        $persistClean = (bool) config('fintech.monitoring.persist_clean', false);

        $results = [];
        foreach ($this->registry->enabled() as $rule) {
            try {
                $result = $rule->evaluate($event);
            } catch (Throwable $e) {
                $this->countFailure($rule->id(), $e);

                continue;
            }
            if ($result === null) {
                continue;
            }
            if ($result->triggered || $result->unnormalized || $persistClean) {
                $results[] = $result;
            }
        }

        $written = [];
        DB::transaction(function () use ($results, $event, $window, $correlationId, &$written): void {
            foreach ($results as $result) {
                if ($this->record($event, $result, $window, $correlationId)) {
                    $written[] = $result;
                    $this->audit->write(
                        'evaluation.recorded', 'monitoring_evaluation', $event->subjectType.':'.$event->subjectId,
                        null, 'system', null,
                        ['rule_id' => $result->ruleId, 'rule_version' => $result->ruleVersion, 'severity' => $result->severity, 'triggered' => $result->triggered],
                        null, $correlationId,
                    );
                }
            }
            $this->cases->openOrJoin($event, $written, $correlationId);
        });

        return $written;
    }

    private function record(MonitoringEvent $event, RuleResult $r, string $window, string $correlationId): bool
    {
        return DB::table('monitoring_evaluations')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'subject_type' => $event->subjectType,
            'subject_id' => $event->subjectId,
            'is_guest' => $event->isGuest,
            'rule_id' => $r->ruleId,
            'rule_version' => $r->ruleVersion,
            'severity' => $r->severity,
            'triggered' => $r->triggered,
            'expected' => $r->expected,
            'actual' => $r->actual,
            'evidence' => json_encode($r->evidence),
            'explanation' => $r->explanation,
            'window_key' => $window,
            'correlation_id' => $correlationId,
            'evaluated_at' => now(),
        ]) > 0;
    }

    private function countFailure(string $ruleId, Throwable $e): void
    {
        try {
            Cache::add(self::FAILURE_COUNTER, 0, 86400);
            Cache::increment(self::FAILURE_COUNTER);
        } catch (Throwable) {
            // The counter is best effort.
        }
        // Class name only: exception messages could carry values.
        Log::warning('monitoring.rule.failed', ['rule_id' => $ruleId, 'exception' => $e::class]);
    }
}
