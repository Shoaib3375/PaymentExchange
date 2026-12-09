<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\OrderSignals;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;

/**
 * MON-CANCEL-001: repeated cancelled orders from the same ip bucket.
 *
 * The signal is read from the existing orders row (created_from_ip, status). IPv4 only: for IPv6 or a
 * missing IP the signal is unavailable and the rule returns null. Thresholds are PLACEHOLDERS (null = inert).
 * Rejected attempts that never create an order are NOT observable here (REQUIRES EXPLICIT OWNER APPROVAL).
 */
final class RepeatedCancellationRule implements RiskRule
{
    public function __construct(private readonly OrderSignals $signals) {}

    public function id(): string
    {
        return 'MON-CANCEL-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'fraud';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        $max = MonitoringConfig::int($this->id(), 'max_cancelled');
        $minutes = MonitoringConfig::int($this->id(), 'window_minutes');
        if ($max === null || $minutes === null || $event->ipBucket === null || $event->subjectType !== MonitoringEvent::SUBJECT_ORDER) {
            return null;
        }
        $found = $this->signals->cancelledInIpBucket($event->subjectId, now()->subMinutes($minutes));
        if ($found === null) {
            return null;
        }

        $triggered = $found['count'] >= $max;
        $evidence = [['kind' => 'ip_bucket', 'ref' => $event->ipBucket, 'note_code' => 'origin']];
        foreach ($found['refs'] as $uuid) {
            $evidence[] = ['kind' => 'order', 'ref' => $uuid, 'note_code' => 'cancelled_same_bucket'];
        }

        return new RuleResult(
            $this->id(), $this->version(), MonitoringConfig::severity($this->id()), $triggered,
            "cancelled_in_{$minutes}m < {$max}", (string) $found['count'], $evidence,
            "{$found['count']} cancelled order(s) from the same ip bucket in the last {$minutes} minutes (threshold {$max}).",
        );
    }
}
