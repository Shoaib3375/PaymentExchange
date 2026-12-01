<?php

namespace App\Domain\Ledger;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read-only trial balance and integrity checks (FE-M02). Runs SELECT statements only: it takes
 * no locks, writes nothing, corrects nothing and overwrites no balance. Amounts are exact decimal
 * strings (brick/math); assets are never summed together.
 */
class TrialBalance
{
    public const SCOPES = ['all', 'v2', 'legacy'];

    /**
     * Totals per asset (currency). Pending journals are excluded.
     *
     * @return list<array{currency_id:int, asset_key:?string, code:string, debit:string, credit:string, difference:string, balanced:bool}>
     */
    public function totalsPerAsset(string $scope = 'all', ?CarbonImmutable $asOf = null, ?string $assetKey = null, ?int $periodId = null): array
    {
        [$where, $bindings] = $this->filters($scope, $asOf, $periodId);
        if ($assetKey !== null) {
            $where .= ' AND c.asset_key = ?';
            $bindings[] = $assetKey;
        }
        $rows = DB::select(
            'SELECT c.id AS currency_id, c.asset_key, c.code, SUM(p.debit) AS d, SUM(p.credit) AS c'
            . ' FROM ledger_postings p JOIN journal_entries j ON j.id = p.journal_entry_id'
            . ' JOIN currencies c ON c.id = p.currency_id'
            . " WHERE j.status IN ('posted','reversed') {$where} GROUP BY c.id, c.asset_key, c.code ORDER BY c.id",
            $bindings,
        );
        $out = [];
        foreach ($rows as $r) {
            $debit = BigDecimal::of($r->d);
            $credit = BigDecimal::of($r->c);
            $diff = $debit->minus($credit);
            $out[] = [
                'currency_id' => (int) $r->currency_id,
                'asset_key'   => $r->asset_key,
                'code'        => (string) $r->code,
                'debit'       => $this->plain($debit),
                'credit'      => $this->plain($credit),
                'difference'  => $this->plain($diff),
                'balanced'    => $diff->isZero(),
            ];
        }

        return $out;
    }

    /**
     * Per-account balances. v2 accounts are signed by their normal side; legacy accounts use the
     * legacy credit-minus-debit convention and are labelled.
     *
     * @return list<array{account_id:int, code:string, engine:string, asset_key:?string, debit:string, credit:string, balance:string, convention:string}>
     */
    public function accountBalances(string $scope = 'all', ?CarbonImmutable $asOf = null, ?string $assetKey = null, ?int $periodId = null): array
    {
        [$where, $bindings] = $this->filters($scope, $asOf, $periodId);
        if ($assetKey !== null) {
            $where .= ' AND c.asset_key = ?';
            $bindings[] = $assetKey;
        }
        $rows = DB::select(
            'SELECT a.id, a.code, a.engine, a.normal_side, c.asset_key, SUM(p.debit) AS d, SUM(p.credit) AS c'
            . ' FROM ledger_postings p JOIN journal_entries j ON j.id = p.journal_entry_id'
            . ' JOIN ledger_accounts a ON a.id = p.ledger_account_id JOIN currencies c ON c.id = a.currency_id'
            . " WHERE j.status IN ('posted','reversed') {$where} GROUP BY a.id, a.code, a.engine, a.normal_side, c.asset_key ORDER BY a.id",
            $bindings,
        );
        $out = [];
        foreach ($rows as $r) {
            $debit = BigDecimal::of($r->d);
            $credit = BigDecimal::of($r->c);
            $debitNormal = $r->engine === 'v2' && $r->normal_side === 'D';
            $out[] = [
                'account_id' => (int) $r->id,
                'code'       => (string) $r->code,
                'engine'     => (string) $r->engine,
                'asset_key'  => $r->asset_key,
                'debit'      => $this->plain($debit),
                'credit'     => $this->plain($credit),
                'balance'    => $this->plain($debitNormal ? $debit->minus($credit) : $credit->minus($debit)),
                'convention' => $r->engine === 'v2' ? 'normal_side_' . $r->normal_side : 'legacy_credit_minus_debit',
            ];
        }

        return $out;
    }

    /**
     * Integrity checks. Each entry has a count and up to 20 ids (journal ids unless stated).
     * Checks that only make sense for v2 are skipped for the legacy scope.
     *
     * @return array<string,array{count:int, ids:list<int|string>}>
     */
    public function integrityFindings(string $scope = 'all'): array
    {
        $engines = $scope === 'all' ? ['v2', 'legacy'] : [$scope];
        $out = [];
        foreach ($engines as $engine) {
            $out["{$engine}.unbalanced_journal"] = $this->ids(
                'SELECT j.id FROM journal_entries j JOIN ledger_postings p ON p.journal_entry_id = j.id'
                . " WHERE j.engine = ? AND j.status IN ('posted','reversed') GROUP BY j.id, p.currency_id"
                . ' HAVING SUM(p.debit) <> SUM(p.credit)',
                [$engine],
            );
            $out["{$engine}.fewer_than_two_postings"] = $this->ids(
                'SELECT j.id FROM journal_entries j LEFT JOIN ledger_postings p ON p.journal_entry_id = j.id'
                . " WHERE j.engine = ? AND j.status IN ('posted','reversed') GROUP BY j.id HAVING COUNT(p.id) < 2",
                [$engine],
            );
            $out["{$engine}.posting_asset_differs_from_account"] = $this->ids(
                'SELECT DISTINCT j.id FROM journal_entries j JOIN ledger_postings p ON p.journal_entry_id = j.id'
                . ' JOIN ledger_accounts a ON a.id = p.ledger_account_id'
                . ' WHERE j.engine = ? AND a.currency_id <> p.currency_id',
                [$engine],
            );
        }
        if (in_array('v2', $engines, true)) {
            $out['v2.incomplete_or_missing_evidence'] = $this->ids(
                'SELECT j.id FROM journal_entries j'
                . " WHERE j.engine = 'v2' AND j.status IN ('posted','reversed') AND ("
                . ' j.accounting_period_id IS NULL OR j.booked_at IS NULL OR j.idempotency_key IS NULL'
                . ' OR j.content_hash IS NULL OR j.posting_reference IS NULL OR j.reference_type IS NULL'
                . ' OR NOT EXISTS (SELECT 1 FROM ledger_audit_events e WHERE e.journal_entry_id = j.id'
                . " AND e.event IN ('journal_posted','journal_reversed','journal_adjusted'))"
                . ' OR NOT EXISTS (SELECT 1 FROM outbox_events o WHERE o.event_type LIKE \'ledger.journal.%\''
                . " AND (o.payload::jsonb #>> '{data,posting_reference}') = j.posting_reference))",
            );
            $out['v2.pending_journal_committed'] = $this->ids(
                "SELECT j.id FROM journal_entries j WHERE j.engine = 'v2' AND j.status = 'pending'",
            );
            $out['v2.reversal_pair_inconsistent'] = $this->ids(
                'SELECT j.id FROM journal_entries j JOIN journal_entries o ON o.id = j.reversal_of'
                . " WHERE j.engine = 'v2' AND j.entry_kind = 'reversal' AND ("
                . " o.status <> 'reversed' OR o.reversed_by_id IS DISTINCT FROM j.id OR EXISTS ("
                . ' SELECT 1 FROM (SELECT ledger_account_id, currency_id, SUM(debit - credit) AS n FROM ledger_postings'
                . ' WHERE journal_entry_id IN (j.id, o.id) GROUP BY ledger_account_id, currency_id) x WHERE x.n <> 0))',
            );
            $out['v2.non_negative_account_is_negative'] = $this->ids(
                'SELECT a.id FROM ledger_accounts a JOIN ledger_postings p ON p.ledger_account_id = a.id'
                . " WHERE a.engine = 'v2' AND a.allow_negative = false GROUP BY a.id, a.normal_side"
                . " HAVING (CASE WHEN a.normal_side = 'D' THEN SUM(p.debit) - SUM(p.credit) ELSE SUM(p.credit) - SUM(p.debit) END) < 0",
            );
            $out['v2.posted_after_period_closed'] = $this->ids(
                'SELECT j.id FROM journal_entries j JOIN accounting_periods ap ON ap.id = j.accounting_period_id'
                . " WHERE j.engine = 'v2' AND ap.status = 'closed' AND j.posted_at > ap.closed_at",
            );
            $out['v2.duplicate_standard_content'] = $this->ids(
                'SELECT MIN(j.id) FROM journal_entries j'
                . " WHERE j.engine = 'v2' AND j.entry_kind = 'standard' AND j.status IN ('posted','reversed')"
                . ' GROUP BY j.content_hash HAVING COUNT(*) > 1',
            );
            $mismatch = [];
            foreach (DB::select("SELECT id, code, trial_balance_hash FROM accounting_periods WHERE status = 'closed' ORDER BY id") as $period) {
                if ($this->periodHash((int) $period->id) !== $period->trial_balance_hash) {
                    $mismatch[] = (string) $period->code;
                }
            }
            $out['v2.closed_period_hash_mismatch'] = ['count' => count($mismatch), 'ids' => array_slice($mismatch, 0, 20)];
        }

        return $out;
    }

    /**
     * Problems that block closing a period: pending journals and per-asset imbalance of the
     * period's v2 postings.
     *
     * @return array{pending:int, unbalanced_assets:list<string>, journals_without_two_postings:int}
     */
    public function periodProblems(int $periodId): array
    {
        $pending = (int) DB::selectOne(
            "SELECT COUNT(*) AS n FROM journal_entries WHERE engine = 'v2' AND accounting_period_id = ? AND status = 'pending'",
            [$periodId],
        )->n;
        $unbalanced = array_map(static fn ($r) => (string) $r->asset_key, DB::select(
            'SELECT c.asset_key FROM ledger_postings p JOIN journal_entries j ON j.id = p.journal_entry_id'
            . ' JOIN currencies c ON c.id = p.currency_id'
            . " WHERE j.engine = 'v2' AND j.accounting_period_id = ? AND j.status IN ('posted','reversed')"
            . ' GROUP BY c.asset_key HAVING SUM(p.debit) <> SUM(p.credit)',
            [$periodId],
        ));
        $thin = (int) DB::selectOne(
            'SELECT COUNT(*) AS n FROM (SELECT j.id FROM journal_entries j LEFT JOIN ledger_postings p ON p.journal_entry_id = j.id'
            . " WHERE j.engine = 'v2' AND j.accounting_period_id = ? AND j.status IN ('posted','reversed')"
            . ' GROUP BY j.id HAVING COUNT(p.id) < 2) x',
            [$periodId],
        )->n;

        return ['pending' => $pending, 'unbalanced_assets' => $unbalanced, 'journals_without_two_postings' => $thin];
    }

    /** sha256 over the sorted (account, asset, debit, credit) totals of a period's v2 postings. */
    public function periodHash(int $periodId): string
    {
        $rows = DB::select(
            'SELECT p.ledger_account_id AS a, p.currency_id AS c, SUM(p.debit) AS d, SUM(p.credit) AS cr'
            . ' FROM ledger_postings p JOIN journal_entries j ON j.id = p.journal_entry_id'
            . " WHERE j.engine = 'v2' AND j.accounting_period_id = ? AND j.status IN ('posted','reversed')"
            . ' GROUP BY p.ledger_account_id, p.currency_id ORDER BY p.ledger_account_id, p.currency_id',
            [$periodId],
        );
        $lines = array_map(
            fn ($r) => $r->a . '|' . $r->c . '|' . $this->plain(BigDecimal::of($r->d)) . '|' . $this->plain(BigDecimal::of($r->cr)),
            $rows,
        );

        return hash('sha256', implode("\n", $lines));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return array{0:string, 1:list<mixed>} */
    private function filters(string $scope, ?CarbonImmutable $asOf, ?int $periodId): array
    {
        $where = '';
        $bindings = [];
        if ($scope !== 'all') {
            $where .= ' AND j.engine = ?';
            $bindings[] = $scope;
        }
        if ($asOf !== null) {
            $where .= " AND (CASE WHEN j.engine = 'v2' THEN j.booked_at ELSE p.created_at END) <= ?";
            $bindings[] = $asOf->utc()->format('Y-m-d H:i:s.uP');
        }
        if ($periodId !== null) {
            $where .= ' AND j.accounting_period_id = ?';
            $bindings[] = $periodId;
        }

        return [$where, $bindings];
    }

    /** @param list<mixed> $bindings @return array{count:int, ids:list<int>} */
    private function ids(string $sql, array $bindings = []): array
    {
        $ids = [];
        foreach (DB::select($sql, $bindings) as $row) {
            $ids[(int) array_values((array) $row)[0]] = true;
        }
        $ids = array_keys($ids);

        return ['count' => count($ids), 'ids' => array_slice($ids, 0, 20)];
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
