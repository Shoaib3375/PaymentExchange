<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\OrderSignals;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;

/**
 * MON-VEL-001: N orders to the same address (by hash) within a window. N and window are PLACEHOLDERS (null = inert).
 */
final class AddressVelocityRule implements RiskRule
{
    public function __construct(private readonly OrderSignals $signals) {}

    public function id(): string
    {
        return 'MON-VEL-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'velocity';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        $max = MonitoringConfig::int($this->id(), 'max_orders');
        $minutes = MonitoringConfig::int($this->id(), 'window_minutes');
        if ($max === null || $minutes === null || $event->addressHash === null || $event->subjectType !== MonitoringEvent::SUBJECT_ORDER) {
            return null;
        }
        $found = $this->signals->sameDestination($event->subjectId, now()->subMinutes($minutes));
        if ($found === null) {
            return null;
        }

        $triggered = $found['count'] >= $max;
        $evidence = [['kind' => 'address_hash', 'ref' => $event->addressHash, 'note_code' => 'destination']];
        foreach ($found['refs'] as $uuid) {
            $evidence[] = ['kind' => 'order', 'ref' => $uuid, 'note_code' => 'same_address'];
        }

        return new RuleResult(
            $this->id(), $this->version(), MonitoringConfig::severity($this->id()), $triggered,
            "orders_in_{$minutes}m < {$max}", (string) $found['count'], $evidence,
            "{$found['count']} order(s) to the same address hash in the last {$minutes} minutes (threshold {$max}).",
        );
    }
}
