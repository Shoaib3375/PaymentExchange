<?php

declare(strict_types=1);

namespace App\Domain\Compliance;

use App\Domain\Compliance\Fraud\FraudSignalProviderInterface;
use App\Domain\Compliance\Geo\GeoLocationProviderInterface;
use App\Domain\Monitoring\JurisdictionPolicy;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;

/**
 * Read-only view of every configurable compliance integration: its driver, whether it is the null
 * driver, and which approval is still pending. Reads configuration only. Enforces nothing, calls nothing.
 */
final class ComplianceIntegrationRegistry
{
    public function __construct(
        private readonly SanctionsScreeningInterface $sanctions,
        private readonly FraudSignalProviderInterface $fraud,
        private readonly GeoLocationProviderInterface $geo,
        private readonly JurisdictionPolicy $jurisdiction,
    ) {}

    /** @return list<array{key: string, label: string, driver: string, is_null: bool, required: bool, pending_approval: list<string>}> */
    public function status(): array
    {
        $rows = [
            ['sanctions_screening', 'Sanctions screening', $this->sanctions->driver(), $this->sanctions->driver() === 'null',
                ['provider selection', 'applicable sanctions lists', 'match thresholds']],
            ['aml_monitoring', 'AML monitoring (MON-* rules)', 'monitoring_rules', $this->inertThresholdRules() !== [],
                ['thresholds ('.count($this->inertThresholdRules()).' rule(s) with null thresholds)']],
            ['fraud_detection', 'Fraud detection', $this->fraud->driver(), $this->fraud->driver() === 'null',
                ['provider selection', 'thresholds']],
            ['jurisdiction_restrictions', 'Jurisdiction restrictions', 'jurisdiction_policy', $this->jurisdiction->isEmpty() && $this->perProductPolicyEmpty(),
                ['jurisdiction rules']],
            ['geolocation', 'Geolocation source', $this->geo->driver(), $this->geo->driver() === 'null',
                ['provider selection', 'jurisdiction rules']],
            ['suspicious_activity_escalation', 'Suspicious-activity escalation', 'guest_manual_review+monitoring_cases',
                ! (bool) config('fintech.guest.manual_review.enabled', false) && ! (bool) config('fintech.monitoring.enabled', false),
                ['thresholds', 'external reporting procedure (counsel)']],
            ['ip_geolocation_privacy', 'IP / geolocation privacy', 'privacy_config',
                config('fintech.compliance.privacy.ip_retention_days') === null,
                ['retention periods', 'owner confirmation of privacy defaults']],
            ['retention', 'Retention and legal hold', 'retention_config', $this->retentionUnset(),
                ['retention periods']],
        ];

        $out = [];
        foreach ($rows as [$key, $label, $driver, $isNull, $pending]) {
            $out[] = [
                'key' => $key,
                'label' => $label,
                'driver' => $driver,
                'is_null' => $isNull,
                'required' => (bool) config("fintech.compliance.readiness_required.{$key}", true),
                'pending_approval' => array_merge(['qualified compliance/legal approval'], $pending),
            ];
        }

        return $out;
    }

    /** @return list<string> MON-* rule ids whose threshold keys are still null */
    private function inertThresholdRules(): array
    {
        $inert = [];
        foreach ((array) config('fintech.monitoring.rules', []) as $id => $cfg) {
            foreach ((array) $cfg as $k => $v) {
                if (! in_array($k, ['enabled', 'severity', 'error_severity'], true) && $v === null) {
                    $inert[] = (string) $id;
                    break;
                }
            }
        }

        return $inert;
    }

    private function perProductPolicyEmpty(): bool
    {
        return (array) config('fintech.compliance.jurisdiction.per_product_policy', []) === [];
    }

    private function retentionUnset(): bool
    {
        foreach ((array) config('fintech.compliance.retention.days', []) as $days) {
            if ($days !== null) {
                return false;
            }
        }

        return true;
    }
}
