<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

/**
 * A deterministic, explainable monitoring rule. Rules only read; they never write, call a provider or
 * change a transaction. evaluate() returns null when the rule is inert (null threshold, empty policy,
 * signal unavailable) so that placeholders stay safe.
 */
interface RiskRule
{
    public function id(): string;

    public function version(): string;

    /** e.g. 'provider_limits', 'velocity', 'jurisdiction', 'sanctions' */
    public function family(): string;

    public function evaluate(MonitoringEvent $event): ?RuleResult;
}
