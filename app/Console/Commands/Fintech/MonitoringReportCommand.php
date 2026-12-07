<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\Monitoring\Models\MonitoringCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fintech:monitoring-report
 *
 * Read-only summary of shadow monitoring: open cases by severity and status, triggered rules, aging.
 * Writes nothing. Opaque ids and counts only. Works whatever the flag state, so history stays reviewable.
 */
class MonitoringReportCommand extends Command
{
    protected $signature = 'fintech:monitoring-report';

    protected $description = 'Read-only report of shadow risk monitoring cases and triggered rules.';

    public function handle(): int
    {
        $this->line('Monitoring enabled: '.(config('fintech.monitoring.enabled') ? 'yes' : 'no').' (mode: shadow, detect-only)');
        if (! Schema::hasTable('monitoring_cases') || ! Schema::hasTable('monitoring_evaluations')) {
            $this->warn('Monitoring tables are missing. Run the migrations. Nothing was read.');

            return self::SUCCESS;
        }

        $open = MonitoringCase::OPEN_STATUSES;
        $rows = DB::table('monitoring_cases')->whereIn('status', $open)
            ->selectRaw('status, highest_severity, COUNT(*) as n')->groupBy('status', 'highest_severity')
            ->orderBy('status')->orderBy('highest_severity')->get();
        $this->line('Open monitoring cases: '.$rows->sum('n'));
        if ($rows->isNotEmpty()) {
            $this->table(['Status', 'Severity', 'Count'], $rows->map(fn ($r) => [$r->status, $r->highest_severity, $r->n])->all());
        }

        $rules = DB::table('monitoring_evaluations')->where('triggered', true)
            ->selectRaw('rule_id, COUNT(*) as n')->groupBy('rule_id')->orderBy('rule_id')->get();
        $this->line('Triggered evaluations by rule:');
        $this->table(['Rule', 'Count'], $rules->map(fn ($r) => [$r->rule_id, $r->n])->all());

        $aging = [
            'over 1 day' => DB::table('monitoring_cases')->whereIn('status', $open)->where('opened_at', '<', now()->subDay())->count(),
            'over 7 days' => DB::table('monitoring_cases')->whereIn('status', $open)->where('opened_at', '<', now()->subDays(7))->count(),
            'over 30 days' => DB::table('monitoring_cases')->whereIn('status', $open)->where('opened_at', '<', now()->subDays(30))->count(),
        ];
        $this->table(['Open case age', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($aging), array_values($aging)));

        return self::SUCCESS;
    }
}
