<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\Compliance\ComplianceIntegrationRegistry;
use App\Domain\Compliance\ScreeningGate;
use Illuminate\Console\Command;

/**
 * fintech:compliance-integrations-status
 *
 * Read-only. Lists every compliance integration, its driver, whether it is on the null driver, and the
 * approval still pending. Exit 1 while any readiness-required integration is on the null driver. The exit
 * code is informational: nothing reads it and nothing is enforced. It is not a compliance statement.
 */
class ComplianceIntegrationsStatusCommand extends Command
{
    protected $signature = 'fintech:compliance-integrations-status';

    protected $description = 'Read-only status of the configurable compliance integrations (informational).';

    public function handle(ComplianceIntegrationRegistry $registry): int
    {
        $blocking = 0;
        $rows = [];
        foreach ($registry->status() as $r) {
            $blocking += ($r['required'] && $r['is_null']) ? 1 : 0;
            $rows[] = [
                $r['key'], $r['driver'], $r['is_null'] ? 'yes' : 'no', $r['required'] ? 'yes' : 'no',
                implode('; ', $r['pending_approval']),
            ];
        }

        $this->line('Compliance integrations (informational; nothing here enforces or claims compliance)');
        $this->table(['integration', 'driver', 'null driver', 'readiness required', 'pending approval'], $rows);

        $gate = ScreeningGate::enabled();
        $required = (array) config('fintech.compliance.sanctions.required_products', []);
        $this->line('fail-closed gate: '.($gate ? 'ENABLED' : 'disabled (default)').'; required products: '.($required === [] ? 'none' : implode(', ', $required)));
        if ($gate && $required !== [] && ! (bool) config('fintech.guest.manual_review.enabled', false)) {
            $this->warn('Gate is active for guest_order but fintech.guest.manual_review.enabled is false: affected orders are held but not visibly flagged.');
        }
        $this->line("{$blocking} readiness-required integration(s) on the null driver.");

        return $blocking > 0 ? self::FAILURE : self::SUCCESS;
    }
}
