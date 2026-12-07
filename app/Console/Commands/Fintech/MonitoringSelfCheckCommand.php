<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\Monitoring\JurisdictionPolicy;
use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * fintech:monitoring-self-check
 *
 * Read-only configuration check: flag, registry, sanctions driver, jurisdiction policy, queue binding, tables.
 * OK / WARN / FAIL lines. Exit code 1 only on FAIL (registry empty or tables missing). Writes nothing.
 */
class MonitoringSelfCheckCommand extends Command
{
    protected $signature = 'fintech:monitoring-self-check';

    protected $description = 'Read-only self-check of the shadow risk monitoring configuration.';

    private bool $failed = false;

    public function handle(RuleRegistry $registry, SanctionsScreeningInterface $screening, JurisdictionPolicy $policy): int
    {
        $this->line('Monitoring self-check (shadow, detect-only; no enforcement mode exists)');

        $this->report(true, 'flag fintech.monitoring.enabled = '.(MonitoringConfig::enabled() ? 'true' : 'false (default: monitoring does nothing)'), warn: false);

        $configuredMode = config('fintech.monitoring.mode', 'shadow');
        $this->report($configuredMode === 'shadow', "mode = shadow (configured: {$configuredMode}); only shadow is implemented, other values are treated as shadow", warn: $configuredMode !== 'shadow');

        $rules = $registry->all();
        $this->report($rules !== [], 'rule registry: '.count($rules).' rule(s): '.implode(', ', array_keys($rules)), fail: $rules === []);

        $inert = [];
        foreach ($rules as $id => $rule) {
            if (! MonitoringConfig::ruleEnabled($id)) {
                $inert[] = "{$id} (toggled off)";
            }
        }
        foreach (['MON-PLIM-001' => 'threshold_pct', 'MON-VEL-001' => 'max_orders', 'MON-ADDR-001' => 'max_orders', 'MON-CANCEL-001' => 'max_cancelled', 'MON-STALL-001' => 'sla_minutes'] as $id => $key) {
            if (MonitoringConfig::rule($id)[$key] ?? null) {
                continue;
            }
            $inert[] = "{$id} (threshold '{$key}' is null: PLACEHOLDER, needs legal/compliance review)";
        }
        $this->report($inert === [], 'inert rules: '.($inert === [] ? 'none' : implode('; ', $inert)), warn: $inert !== []);

        $isNull = $screening instanceof NullSanctionsScreening;
        $this->report($isNull, 'sanctions driver = '.$screening->driver().($isNull ? ' (NOT SCREENED: no sanctions screening is performed)' : ''), warn: $isNull);

        $this->report($policy->isEmpty(), 'jurisdiction policy is '.($policy->isEmpty() ? 'EMPTY (MON-JUR-001 inert; needs legal/compliance review)' : count($policy->entries()).' entr(y/ies) (confirm legal review)'), warn: $policy->isEmpty());

        $connection = (string) config('queue.default');
        $this->report($connection !== 'sync', "queue connection = {$connection}, queue name = ".MonitoringConfig::queue().($connection === 'sync' ? ' (sync runs evaluation inline; use a real queue and a worker for the monitoring queue)' : ''), warn: $connection === 'sync');

        $tables = ['monitoring_evaluations', 'monitoring_cases', 'monitoring_audit_entries'];
        $missing = array_values(array_filter($tables, fn ($t) => ! Schema::hasTable($t)));
        $this->report($missing === [], 'tables: '.($missing === [] ? 'present' : 'missing '.implode(', ', $missing)), fail: $missing !== []);

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function report(bool $ok, string $message, bool $warn = false, bool $fail = false): void
    {
        if ($fail) {
            $this->failed = true;
            $this->error('FAIL  '.$message);

            return;
        }
        $warn ? $this->warn('WARN  '.$message) : $this->info('OK    '.$message);
    }
}
