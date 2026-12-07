<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;

/**
 * MON-SCR-001: flags a screening 'hit' or 'error' returned by the configured screening driver.
 * With the default null driver the status is 'not_screened' and the rule never triggers (returns null).
 * It records the outcome for human review only and never blocks anything.
 */
final class SanctionsScreeningRule implements RiskRule
{
    public function __construct(private readonly SanctionsScreeningInterface $screening) {}

    public function id(): string
    {
        return 'MON-SCR-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'sanctions';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        if ($event->addressHash === null) {
            return null;
        }
        $result = $this->screening->screen(new ScreeningSubject(
            $event->subjectId, $event->addressHash, $event->assetCode, $event->network, $event->jurisdictionCode,
        ));
        if ($result->status === ScreeningResult::NOT_SCREENED) {
            return null;
        }

        $evidence = [
            ['kind' => 'order', 'ref' => $event->subjectId, 'note_code' => 'subject'],
            ['kind' => 'address_hash', 'ref' => $event->addressHash, 'note_code' => 'screened'],
            ['kind' => 'screening_driver', 'ref' => $result->driver, 'note_code' => 'list_version='.(string) $result->listVersion],
        ];
        if ($result->providerRef !== null) {
            $evidence[] = ['kind' => 'provider_ref', 'ref' => $result->providerRef, 'note_code' => 'screening'];
        }

        $severity = match ($result->status) {
            ScreeningResult::HIT => MonitoringConfig::severity($this->id(), fallback: 'high'),
            ScreeningResult::ERROR => MonitoringConfig::severity($this->id(), 'error_severity', 'low'),
            default => 'low',
        };
        $triggered = in_array($result->status, [ScreeningResult::HIT, ScreeningResult::ERROR], true);

        return new RuleResult(
            $this->id(), $this->version(), $severity, $triggered,
            'screening_status = clear', $result->status, $evidence,
            "Screening driver '{$result->driver}' returned '{$result->status}'. Recorded for human review only.",
        );
    }
}
