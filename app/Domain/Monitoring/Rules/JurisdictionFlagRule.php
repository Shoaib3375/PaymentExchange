<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\JurisdictionPolicy;
use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;

/**
 * MON-JUR-001: the observed jurisdiction_code has a 'review' or 'deny' entry in the monitoring policy.
 * Flags only. An empty policy (the default, needs legal/compliance review) never triggers: the rule is inert.
 */
final class JurisdictionFlagRule implements RiskRule
{
    public function __construct(private readonly JurisdictionPolicy $policy) {}

    public function id(): string
    {
        return 'MON-JUR-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'jurisdiction';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        if ($this->policy->isEmpty() || $event->jurisdictionCode === null) {
            return null;
        }
        $decision = $this->policy->decide($event->jurisdictionCode);
        if ($decision === JurisdictionPolicy::UNKNOWN) {
            return null;
        }
        $triggered = in_array($decision, [JurisdictionPolicy::REVIEW, JurisdictionPolicy::DENY], true);
        $severity = $decision === JurisdictionPolicy::DENY ? MonitoringConfig::severity($this->id(), fallback: 'high') : 'medium';

        return new RuleResult(
            $this->id(), $this->version(), $severity, $triggered,
            'policy_decision = allow', $decision,
            [
                ['kind' => 'order', 'ref' => $event->subjectId, 'note_code' => 'subject'],
                ['kind' => 'jurisdiction', 'ref' => $event->jurisdictionCode, 'note_code' => 'policy_'.$decision],
            ],
            $triggered
                ? "Observed jurisdiction {$event->jurisdictionCode} is marked '{$decision}' in the monitoring policy. Flagged for review only."
                : "Observed jurisdiction {$event->jurisdictionCode} is allowed by the monitoring policy.",
        );
    }
}
