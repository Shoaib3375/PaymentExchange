<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * FE-M02: DRY-RUN ONLY backfill plan. Compares the legacy wallet balances with the balances of
 * the v2 customer liability accounts per user and asset and prints the differences and the
 * PROPOSED opening-balance lines (Q9 proposed default: opening balances at cut-over).
 *
 * It never writes: there is no apply mode, it opens no reconciliation case and it does not call
 * the posting service. Applying a backfill needs owner approval (Q9, Q22), accountant review,
 * a fresh backup and restore test, and a separate change. Guest orders are ignored: wallets belong
 * to users, and guest flows never reach the ledger. Pooled legacy currencies are listed
 * separately (Q22, owner decision pending).
 *
 *   docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan fintech:ledger-shadow-compare
 */
class LedgerShadowCompare extends Command
{
    protected $signature = 'fintech:ledger-shadow-compare
        {--json : Print JSON}
        {--sample= : Limit the number of differences printed}
        {--apply : Not supported; refused}';

    protected $description = 'FE-M02: dry-run comparison of wallet balances and the v2 ledger (no writes, no apply mode)';

    public function handle(): int
    {
        if ($this->option('apply')) {
            $this->error('Refused: this command is dry-run only. A backfill needs owner approval and a separate change.');

            return self::FAILURE;
        }

        $wallets = DB::select(
            'SELECT w.user_id, w.currency_id, w.balance, c.asset_key, c.code, c.legacy_pooled FROM wallets w'
            . ' JOIN currencies c ON c.id = w.currency_id ORDER BY w.user_id, w.currency_id',
        );
        $ledger = [];
        $rows = DB::select(
            'SELECT a.owner_id, a.currency_id, COALESCE(SUM(p.credit), 0) AS c, COALESCE(SUM(p.debit), 0) AS d'
            . ' FROM ledger_accounts a LEFT JOIN ledger_postings p ON p.ledger_account_id = a.id'
            . " WHERE a.engine = 'v2' AND a.account_type_code = 'USER_LIABILITY' AND a.owner_type = 'user'"
            . ' GROUP BY a.owner_id, a.currency_id',
        );
        foreach ($rows as $r) {
            $ledger[$r->owner_id . ':' . $r->currency_id] = BigDecimal::of($r->c)->minus(BigDecimal::of($r->d));
        }

        $differences = [];
        $pooled = [];
        $matched = 0;
        foreach ($wallets as $w) {
            $walletBalance = BigDecimal::of($w->balance);
            $ledgerBalance = $ledger[$w->user_id . ':' . $w->currency_id] ?? BigDecimal::zero();
            $diff = $walletBalance->minus($ledgerBalance);
            if ($w->legacy_pooled) {
                $pooled[] = ['user_id' => (int) $w->user_id, 'currency' => $w->code, 'wallet_balance' => $this->plain($walletBalance)];

                continue;
            }
            if ($diff->isZero()) {
                $matched++;

                continue;
            }
            $differences[] = [
                'user_id'                  => (int) $w->user_id,
                'asset_key'                => $w->asset_key,
                'currency'                 => $w->code,
                'wallet_balance'           => $this->plain($walletBalance),
                'ledger_balance'           => $this->plain($ledgerBalance),
                'difference'               => $this->plain($diff),
                'proposed_opening_balance' => [
                    'entry_kind' => 'opening_balance',
                    'customer_side' => $diff->isPositive() ? 'C' : 'D',
                    'amount' => $this->plain($diff->abs()),
                    'status' => 'PROPOSED, NOT APPLIED. Needs owner approval (Q9), accountant review and M09a.',
                ],
            ];
        }
        $total = count($differences);
        if ($this->option('sample') !== null) {
            $differences = array_slice($differences, 0, max(0, (int) $this->option('sample')));
        }

        $report = [
            'database'           => DB::connection()->getDatabaseName(),
            'writes'             => 'none',
            'wallets_checked'    => count($wallets),
            'wallets_matching'   => $matched,
            'differences_total'  => $total,
            'differences'        => $differences,
            'pooled_legacy'      => $pooled,
            'note'               => 'Dry run. Nothing was posted, no balance was changed, no case was opened.',
        ];
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->line("Database: {$report['database']}   writes: none");
        $this->line("Wallets checked: {$report['wallets_checked']}   matching: {$matched}   differences: {$total}   pooled legacy: " . count($pooled));
        foreach ($differences as $d) {
            $this->line("user {$d['user_id']} {$d['currency']}: wallet {$d['wallet_balance']} ledger {$d['ledger_balance']} diff {$d['difference']}");
        }
        $this->line($report['note']);

        return self::SUCCESS;
    }

    private function plain(BigDecimal $value): string
    {
        $text = (string) $value;
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
