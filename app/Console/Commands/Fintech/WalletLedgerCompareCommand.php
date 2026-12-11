<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Services\Fintech\WalletLedgerComparator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * fintech:wallet-ledger-compare (Phase 2B-2, O5). READ-ONLY on money.
 *
 * Compares the operational wallets.balance (current source of truth) with the ledger balance of the
 * wallet's customer account, per wallet: MATCH, DRIFT (with the decimal difference operational - ledger)
 * or NOT_COMPARABLE (ledger disabled, no ledger account, ambiguous mapping). It never corrects, posts or
 * overwrites. On DRIFT it opens ONE idempotent wallet_ledger_drift reconciliation case per wallet (a
 * re-run reports the existing case) and one outbox event wallet.ledger_drift_detected for a new case.
 *
 * REQUIRED operational check. Exit codes:
 *   0 PASSED  at least one wallet was compared and every compared wallet MATCHes
 *   1 FAILED  at least one DRIFT
 *   2 USAGE   invalid or unknown --wallet
 *   3 SKIPPED nothing was comparable (ledger disabled, no mapped account); --allow-skip turns it into 0
 *
 * Not scheduled: the cadence is an owner/ops decision (docs/fintech/LEDGER_AUTHORITY.md).
 */
class WalletLedgerCompareCommand extends Command
{
    use ReportsCheckOutcome;

    protected $signature = 'fintech:wallet-ledger-compare
                            {--wallet= : Only this wallet id}
                            {--json : Print JSON}
                            {--allow-skip : Exit 0 instead of 3 when nothing was comparable (only for callers that run it with the ledger off on purpose)}';

    protected $description = 'Read-only: compare operational wallet balances with the ledger (MATCH/DRIFT/NOT_COMPARABLE); opens one reconciliation case per drifting wallet, never corrects (Phase 2B-2).';

    public const EXIT_USAGE = 2;

    public function handle(WalletLedgerComparator $comparator): int
    {
        $walletId = null;
        if ($this->option('wallet') !== null) {
            $raw = (string) $this->option('wallet');
            if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
                $this->error('USAGE: --wallet must be a positive integer wallet id.');

                return self::EXIT_USAGE;
            }
            $walletId = (int) $raw;
            if (! DB::table('wallets')->where('id', $walletId)->exists()) {
                $this->error("USAGE: wallet {$walletId} does not exist.");

                return self::EXIT_USAGE;
            }
        }

        $results = $comparator->compare($walletId);

        $counts = [
            WalletLedgerComparator::STATUS_MATCH => 0,
            WalletLedgerComparator::STATUS_DRIFT => 0,
            WalletLedgerComparator::STATUS_NOT_COMPARABLE => 0,
        ];
        $reasons = [];
        foreach ($results as $r) {
            $counts[$r['status']]++;
            if ($r['reason'] !== null) {
                $reasons[$r['reason']] = ($reasons[$r['reason']] ?? 0) + 1;
            }
        }
        $compared = $counts[WalletLedgerComparator::STATUS_MATCH] + $counts[WalletLedgerComparator::STATUS_DRIFT];

        // Case writes happen after the read-only snapshot, each in its own short transaction.
        $casesOpened = 0;
        foreach ($results as $i => $r) {
            if ($r['status'] !== WalletLedgerComparator::STATUS_DRIFT) {
                continue;
            }
            $case = $comparator->openDriftCase($r);
            $results[$i]['case_id'] = $case['case_id'];
            $casesOpened += $case['created'] ? 1 : 0;
        }

        $summary = [
            'database' => DB::connection()->getDatabaseName(),
            'ledger_enabled' => (bool) config('fintech.ledger.enabled', false),
            'source_of_truth' => 'operational wallets.balance (fintech.ledger.authoritative = false)',
            'wallets' => count($results),
            'compared' => $compared,
            'matched' => $counts[WalletLedgerComparator::STATUS_MATCH],
            'drift' => $counts[WalletLedgerComparator::STATUS_DRIFT],
            'not_comparable' => $counts[WalletLedgerComparator::STATUS_NOT_COMPARABLE],
            'not_comparable_reasons' => $reasons,
            'cases_opened' => $casesOpened,
            'corrections' => 'none',
        ];

        if ($compared === 0) {
            $reasonText = $reasons === []
                ? 'no wallet exists'
                : implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($reasons), $reasons));
            $exit = $this->skipped(
                "fintech:wallet-ledger-compare: no wallet could be compared with the ledger ({$reasonText}); nothing was verified.",
                $summary + ['results' => $results],
            );
            if (! $this->wantsJsonOutcome()) {
                $this->printReport($summary, $results);
            }
        } else {
            $failedRun = $counts[WalletLedgerComparator::STATUS_DRIFT] > 0;

            if ($this->wantsJsonOutcome()) {
                $this->line((string) json_encode(
                    ['outcome' => $failedRun ? 'failed' : 'passed'] + $summary + ['results' => $results],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
                ));
            } else {
                $this->printReport($summary, $results);
            }

            $exit = $failedRun
                ? $this->failed("{$summary['drift']} wallet(s) DRIFT from the ledger; one open wallet_ledger_drift case per wallet ({$casesOpened} new). Nothing was corrected.")
                : $this->passed("{$compared} wallet(s) compared, all MATCH ({$summary['not_comparable']} NOT_COMPARABLE). Nothing was corrected.");
        }

        // Monitoring hook (structured log lines), written after the command output so that a log channel
        // writing to the console never precedes the "SKIPPED:" first line.
        foreach ($results as $r) {
            if ($r['status'] === WalletLedgerComparator::STATUS_DRIFT) {
                WalletLedgerComparator::logDrift($r);
            }
        }
        Log::info('fintech.wallet_ledger_compare', array_diff_key($summary, ['source_of_truth' => true]) + ['exit' => $exit]);

        return $exit;
    }

    /**
     * @param  array<string,mixed>  $summary
     * @param  list<array<string,mixed>>  $results
     */
    private function printReport(array $summary, array $results): void
    {
        $this->line("Database: {$summary['database']}   ledger enabled: ".($summary['ledger_enabled'] ? 'yes' : 'no').'   source of truth: operational wallets.balance   corrections: none');
        $this->line(sprintf(
            'Wallets: %d   compared: %d   MATCH: %d   DRIFT: %d   NOT_COMPARABLE: %d   cases opened: %d',
            $summary['wallets'], $summary['compared'], $summary['matched'], $summary['drift'], $summary['not_comparable'], $summary['cases_opened'],
        ));

        // MATCH rows are counted only; DRIFT and NOT_COMPARABLE rows are listed (ids and amounts only).
        $rows = [];
        foreach ($results as $r) {
            if ($r['status'] === WalletLedgerComparator::STATUS_MATCH) {
                continue;
            }
            $rows[] = [
                $r['wallet_id'], $r['currency'], $r['status'], $r['operational'], $r['ledger'] ?? '-',
                $r['difference'] ?? '-', $r['ledger_account_id'] ?? '-', $r['reason'] ?? '-', $r['case_id'] ?? '-',
            ];
        }
        if ($rows !== []) {
            $this->table(['wallet', 'currency', 'status', 'operational', 'ledger', 'difference', 'ledger_account', 'reason', 'case'], $rows);
        }
    }
}
