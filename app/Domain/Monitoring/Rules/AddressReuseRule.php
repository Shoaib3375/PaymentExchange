<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\OrderSignals;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;

/**
 * MON-ADDR-001: one address (by hash) reused across more than N guest orders. N is a PLACEHOLDER (null = inert).
 */
final class AddressReuseRule implements RiskRule
{
    public function __construct(private readonly OrderSignals $signals) {}

    public function id(): string
    {
        return 'MON-ADDR-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'address_reuse';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        $max = MonitoringConfig::int($this->id(), 'max_orders');
        if ($max === null || $event->addressHash === null || ! $event->isGuest || $event->subjectType !== MonitoringEvent::SUBJECT_ORDER) {
            return null;
        }
        $found = $this->signals->sameDestination($event->subjectId, null, guestOnly: true);
        if ($found === null) {
            return null;
        }

        $triggered = $found['count'] > $max;
        $evidence = [['kind' => 'address_hash', 'ref' => $event->addressHash, 'note_code' => 'destination']];
        foreach ($found['refs'] as $uuid) {
            $evidence[] = ['kind' => 'order', 'ref' => $uuid, 'note_code' => 'same_address'];
        }

        return new RuleResult(
            $this->id(), $this->version(), MonitoringConfig::severity($this->id()), $triggered,
            "guest_orders_per_address <= {$max}", (string) $found['count'], $evidence,
            "Address hash used by {$found['count']} guest order(s) (threshold: more than {$max}).",
        );
    }
}
