<?php

namespace App\Console\Commands;

use App\Domain\Ledger\TrialBalance;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * FE-M02: READ-ONLY trial balance per asset with ledger integrity checks.
 *
 * It runs SELECT statements only (inside a READ ONLY REPEATABLE READ transaction when it owns the
 * transaction, so the database itself refuses writes). It takes no locks, writes nothing,
 * corrects no discrepancy and overwrites no balance. There is no fix or apply option.
 *
 *   docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan fintech:ledger-trial-balance
 *
 * Exit code 0: balanced, no findings. With --fail-on-imbalance the exit code is 1 when any
 * selected asset is unbalanced or any integrity finding exists.
 */
class LedgerTrialBalance extends Command
{
    protected $signature = 'fintech:ledger-trial-balance
        {--asset= : Only this canonical asset key}
        {--as-of= : ISO-8601 timestamp (booked_at for v2, created_at for legacy postings)}
        {--period= : Only v2 journals of this accounting period code}
        {--scope=all : all, v2 or legacy}
        {--accounts : Also list per-account balances}
        {--json : Print JSON}
        {--fail-on-imbalance : Exit 1 on imbalance or any integrity finding}';

    protected $description = 'FE-M02: read-only trial balance per asset and ledger integrity checks (no writes, no corrections)';

    public function handle(TrialBalance $trial): int
    {
        $scope = (string) $this->option('scope');
        if (! in_array($scope, TrialBalance::SCOPES, true)) {
            $this->error('Invalid --scope. Use all, v2 or legacy.');

            return self::INVALID;
        }
        $asOf = null;
        if ($this->option('as-of') !== null) {
            try {
                $asOf = CarbonImmutable::parse((string) $this->option('as-of'));
            } catch (Throwable) {
                $this->error('Invalid --as-of timestamp.');

                return self::INVALID;
            }
        }

        $ownsTransaction = DB::transactionLevel() === 0;
        if ($ownsTransaction) {
            DB::beginTransaction();
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        }
        try {
            $periodId = null;
            if ($this->option('period') !== null) {
                $period = DB::selectOne('SELECT id FROM accounting_periods WHERE code = ?', [(string) $this->option('period')]);
                if ($period === null) {
                    $this->error('Unknown period code.');

                    return self::INVALID;
                }
                $periodId = (int) $period->id;
            }
            $asset = $this->option('asset') !== null ? (string) $this->option('asset') : null;
            $report = [
                'database' => DB::connection()->getDatabaseName(),
                'writes'   => 'none',
                'scope'    => $scope,
                'totals'   => $trial->totalsPerAsset($scope, $asOf, $asset, $periodId),
                'findings' => $trial->integrityFindings($scope),
            ];
            if ($this->option('accounts')) {
                $report['accounts'] = $trial->accountBalances($scope, $asOf, $asset, $periodId);
            }
        } finally {
            if ($ownsTransaction) {
                DB::rollBack();
            }
        }

        $unbalanced = array_filter($report['totals'], static fn (array $t) => ! $t['balanced']);
        $findings = array_filter($report['findings'], static fn (array $f) => $f['count'] > 0);
        $report['status'] = ($unbalanced === [] && $findings === []) ? 'OK' : 'ATTENTION';

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line("Database: {$report['database']}   scope: {$scope}   writes: none");
            $this->table(
                ['asset', 'debit', 'credit', 'difference', 'state'],
                array_map(static fn (array $t) => [
                    $t['asset_key'] ?? ('currency#' . $t['currency_id']), $t['debit'], $t['credit'], $t['difference'],
                    $t['balanced'] ? 'BALANCED' : 'UNBALANCED',
                ], $report['totals']),
            );
            foreach ($report['findings'] as $name => $f) {
                $this->line(sprintf('%-45s %s%s', $name, $f['count'], $f['count'] > 0 ? '  ids: ' . implode(',', $f['ids']) : ''));
            }
            if (isset($report['accounts'])) {
                $this->table(
                    ['account', 'engine', 'asset', 'debit', 'credit', 'balance', 'convention'],
                    array_map(static fn (array $a) => [$a['code'], $a['engine'], $a['asset_key'], $a['debit'], $a['credit'], $a['balance'], $a['convention']], $report['accounts']),
                );
            }
            $this->line('Status: ' . $report['status'] . '. Nothing was changed or corrected.');
        }

        return ($this->option('fail-on-imbalance') && $report['status'] !== 'OK') ? self::FAILURE : self::SUCCESS;
    }
}
