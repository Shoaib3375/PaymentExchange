<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\OrderSignals;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;
use App\Models\Order;

/**
 * MON-STALL-001: an order flagged for manual review (orders.manual_review_at) is older than an SLA.
 * Reads the manual-review columns only. SLA minutes is a PLACEHOLDER (null = inert).
 * It never touches the order or the manual-review service.
 */
final class ManualReviewStallRule implements RiskRule
{
    public function __construct(private readonly OrderSignals $signals) {}

    public function id(): string
    {
        return 'MON-STALL-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'manual_review_sla';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        $sla = MonitoringConfig::int($this->id(), 'sla_minutes');
        if ($sla === null || $event->subjectType !== MonitoringEvent::SUBJECT_ORDER) {
            return null;
        }
        $order = $this->signals->order($event->subjectId);
        if ($order === null || $order->manual_review_at === null) {
            return null;
        }
        if (in_array($order->status, array_merge(Order::TERMINAL_STATUSES, ['cancelled', 'refunded']), true)) {
            return null;
        }

        $age = (int) $order->manual_review_at->diffInMinutes(now(), true);
        $triggered = $age >= $sla;

        return new RuleResult(
            $this->id(), $this->version(), MonitoringConfig::severity($this->id()), $triggered,
            "manual_review_age_minutes < {$sla}", (string) $age,
            [
                ['kind' => 'order', 'ref' => $event->subjectId, 'note_code' => 'manual_review'],
                ['kind' => 'manual_review_reason', 'ref' => (string) $order->manual_review_reason, 'note_code' => 'reason_code'],
            ],
            "Order has been in manual review for {$age} minutes (SLA {$sla}).",
        );
    }
}
