<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Models\OutboxEvent;
use App\Models\ReconciliationCase;
use App\Services\Reconciliation\SeverityClassifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Phase 2B-2 (O5): read-only comparison of the OPERATIONAL wallet balance (wallets.balance, the current
 * source of truth) with the ledger-derived balance of the wallet's customer account. It never corrects,
 * posts, overwrites or locks anything. See docs/fintech/LEDGER_AUTHORITY.md.
 *
 * Mapping per wallet (user_id, currency_id), user-owned ledger accounts of customer kind:
 *   - legacy engine: account_type = 'customer_asset' (the account WalletLedgerService mirrors every wallet
 *     movement into, LedgerService::customerAssetAccount);
 *   - v2 engine: account_type_code = 'USER_LIABILITY'.
 * Exactly one -> compared. None -> NOT_COMPARABLE (no_ledger_account). More than one -> NOT_COMPARABLE
 * (ambiguous_ledger_mapping; the tool does not guess which engine is right). Ledger disabled -> every
 * wallet NOT_COMPARABLE (ledger_disabled). Never PASS without a comparison.
 *
 * Ledger balance = SUM over the account's postings, signed by the account's normal side (D: debit - credit,
 * otherwise credit - debit), the same convention as LedgerBalanceReader. Raw sums at scale 18 are used
 * instead of LedgerBalanceReader::balance() because that needs a canonical asset key per currency, which
 * legacy currencies do not have; the sums are exact (postings are numeric(40,18)).
 *
 * Drift opens at most ONE open reconciliation case per wallet (case type wallet_ledger_drift, internal_ref
 * 'wallet:<id>'), serialized by a transaction-scoped advisory lock, plus one outbox event for a NEW case.
 * Output and evidence carry ids, currency codes and amounts only (no names, emails or addresses).
 */
final class WalletLedgerComparator
{
    public const STATUS_MATCH = 'MATCH';

    public const STATUS_DRIFT = 'DRIFT';

    public const STATUS_NOT_COMPARABLE = 'NOT_COMPARABLE';

    public const REASON_LEDGER_DISABLED = 'ledger_disabled';

    public const REASON_NO_ACCOUNT = 'no_ledger_account';

    public const REASON_AMBIGUOUS = 'ambiguous_ledger_mapping';

    /** Existing case type (reconciliation_cases_case_type_check; Fintech\ReconciliationCase::TYPE_WALLET_LEDGER_DRIFT). */
    public const CASE_TYPE = 'wallet_ledger_drift';

    public const EVENT_TYPE = 'wallet.ledger_drift_detected';

    private const SCALE = 18;

    private const CHUNK = 500;

    /**
     * Compare every wallet (or one). Read-only: runs inside a REPEATABLE READ READ ONLY transaction when it
     * owns the transaction, so the wallet and ledger figures come from one snapshot and the database refuses
     * writes.
     *
     * @return list<array{wallet_id:int, currency_id:int, currency:string, status:string, operational:string, ledger:?string, difference:?string, ledger_account_id:?int, engine:?string, reason:?string, case_id:?int}>
     */
    public function compare(?int $walletId = null): array
    {
        $owns = DB::transactionLevel() === 0;
        if ($owns) {
            DB::beginTransaction();
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        }

        try {
            return $this->read($walletId);
        } finally {
            if ($owns) {
                DB::rollBack();
            }
        }
    }

    /**
     * Open (or find) the one open drift case for a DRIFT result. Idempotent: a re-run returns the existing
     * open case and writes nothing. Never touches the wallet, the ledger or the journal.
     *
     * @param  array{wallet_id:int, currency_id:int, currency:string, status:string, operational:string, ledger:?string, difference:?string, ledger_account_id:?int, engine:?string}  $result
     * @return array{case_id:int, created:bool}
     */
    public function openDriftCase(array $result, string $command = 'fintech:wallet-ledger-compare'): array
    {
        if ($result['status'] !== self::STATUS_DRIFT) {
            throw new \LogicException('Only a DRIFT result opens a wallet_ledger_drift case.');
        }

        $walletId = (int) $result['wallet_id'];
        $ref = 'wallet:'.$walletId;

        return DB::transaction(function () use ($result, $walletId, $ref, $command) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['wallet_ledger_drift:'.$ref]);

            $existing = ReconciliationCase::query()
                ->where('case_type', self::CASE_TYPE)
                ->where('internal_ref', $ref)
                ->whereIn('status', ReconciliationCase::OPEN_STATUSES)
                ->orderBy('id')
                ->first();
            if ($existing !== null) {
                return ['case_id' => (int) $existing->id, 'created' => false];
            }

            $severity = $this->severity((string) $result['difference'], (string) $result['currency']);
            $hours = (int) config("fintech.reconciliation.default_sla_hours.{$severity}", 24);
            $comparedAt = now()->toIso8601ZuluString();

            $case = ReconciliationCase::create([
                'order_id' => null,
                'case_type' => self::CASE_TYPE,
                'severity' => $severity,
                'status' => ReconciliationCase::STATUS_OPEN,
                'description' => 'Operational wallet balance differs from the ledger balance of its customer account. Detected by '.$command.'. Nothing was corrected; the operational balance remains the source of truth.',
                'internal_ref' => $ref,
                'asset_code' => $result['currency'],
                'source_a' => 'wallet',
                'source_b' => 'ledger',
                // amount columns are scale 8; the exact scale-18 figures are in the evidence.
                'amount_a' => bcadd($result['operational'], '0', 8),
                'amount_b' => bcadd((string) $result['ledger'], '0', 8),
                'difference_amount' => bcadd((string) $result['difference'], '0', 8),
                'evidence' => [
                    'wallet_id' => $walletId,
                    'currency_id' => (int) $result['currency_id'],
                    'ledger_account_id' => $result['ledger_account_id'],
                    'engine' => $result['engine'],
                    'operational' => $result['operational'],
                    'ledger' => $result['ledger'],
                    'difference' => $result['difference'],
                    'compared_at' => $comparedAt,
                    'command' => $command,
                ],
                'opened_at' => now(),
                'sla_due_at' => now()->addHours($hours),
            ]);

            $data = [
                'case_id' => (int) $case->id,
                'wallet_id' => $walletId,
                'currency' => $result['currency'],
                'operational' => $result['operational'],
                'ledger' => $result['ledger'],
                'difference' => $result['difference'],
            ];
            $eventId = (string) Str::uuid();
            OutboxEvent::create([
                'event_id' => $eventId,
                'event_type' => self::EVENT_TYPE,
                'payload' => [
                    'event_id' => $eventId,
                    'event_type' => self::EVENT_TYPE,
                    'event_version' => '1.0',
                    'occurred_at' => $comparedAt,
                    'producer' => 'agio-paymentexchange',
                    'entity' => ['type' => 'wallet', 'id' => (string) $walletId],
                    'data' => $data,
                ],
            ]);

            return ['case_id' => (int) $case->id, 'created' => true];
        });
    }

    /** @return list<array<string,mixed>> */
    private function read(?int $walletId): array
    {
        $ledgerEnabled = (bool) config('fintech.ledger.enabled', false);
        $results = [];

        $query = DB::table('wallets as w')
            ->join('currencies as c', 'c.id', '=', 'w.currency_id')
            ->select(['w.id', 'w.user_id', 'w.currency_id', 'w.balance', 'c.code'])
            ->when($walletId !== null, fn ($q) => $q->where('w.id', $walletId));

        $query->chunkById(self::CHUNK, function ($wallets) use ($ledgerEnabled, &$results) {
            $accounts = $ledgerEnabled ? $this->accountsFor($wallets) : [];

            foreach ($wallets as $w) {
                $operational = bcadd((string) $w->balance, '0', self::SCALE);
                $row = [
                    'wallet_id' => (int) $w->id,
                    'currency_id' => (int) $w->currency_id,
                    'currency' => (string) $w->code,
                    'status' => self::STATUS_NOT_COMPARABLE,
                    'operational' => self::plain($operational),
                    'ledger' => null,
                    'difference' => null,
                    'ledger_account_id' => null,
                    'engine' => null,
                    'reason' => null,
                    'case_id' => null,
                ];

                if (! $ledgerEnabled) {
                    $results[] = array_merge($row, ['reason' => self::REASON_LEDGER_DISABLED]);

                    continue;
                }

                $mapped = $accounts[$w->user_id.':'.$w->currency_id] ?? [];
                if ($mapped === []) {
                    $results[] = array_merge($row, ['reason' => self::REASON_NO_ACCOUNT]);

                    continue;
                }
                if (count($mapped) > 1) {
                    $results[] = array_merge($row, ['reason' => self::REASON_AMBIGUOUS]);

                    continue;
                }

                $account = $mapped[0];
                $ledger = ($account->normal_side ?? 'C') === 'D'
                    ? bcsub((string) $account->d, (string) $account->c, self::SCALE)
                    : bcsub((string) $account->c, (string) $account->d, self::SCALE);
                $difference = bcsub($operational, $ledger, self::SCALE);

                $results[] = array_merge($row, [
                    'status' => bccomp($difference, '0', self::SCALE) === 0 ? self::STATUS_MATCH : self::STATUS_DRIFT,
                    'ledger' => self::plain($ledger),
                    'difference' => self::plain($difference),
                    'ledger_account_id' => (int) $account->id,
                    'engine' => (string) $account->engine,
                ]);
            }
        }, 'w.id', 'id');

        return $results;
    }

    /**
     * Customer accounts (legacy customer_asset, v2 USER_LIABILITY) of the users in this chunk, with their
     * posting sums, keyed "user_id:currency_id".
     *
     * @return array<string, list<object>>
     */
    private function accountsFor(iterable $wallets): array
    {
        $userIds = [];
        foreach ($wallets as $w) {
            $userIds[(int) $w->user_id] = true;
        }
        if ($userIds === []) {
            return [];
        }

        $rows = DB::table('ledger_accounts as a')
            ->leftJoin('ledger_postings as p', 'p.ledger_account_id', '=', 'a.id')
            ->where('a.owner_type', 'user')
            ->whereIn('a.owner_id', array_keys($userIds))
            ->where(function ($q) {
                $q->where(fn ($l) => $l->where('a.engine', 'legacy')->where('a.account_type', 'customer_asset'))
                    ->orWhere(fn ($v) => $v->where('a.engine', 'v2')->where('a.account_type_code', 'USER_LIABILITY'));
            })
            ->groupBy('a.id', 'a.owner_id', 'a.currency_id', 'a.engine', 'a.normal_side')
            ->orderBy('a.id')
            ->get([
                'a.id', 'a.owner_id', 'a.currency_id', 'a.engine', 'a.normal_side',
                DB::raw('COALESCE(SUM(p.debit), 0) AS d'),
                DB::raw('COALESCE(SUM(p.credit), 0) AS c'),
            ]);

        $map = [];
        foreach ($rows as $r) {
            $map[$r->owner_id.':'.$r->currency_id][] = $r;
        }

        return $map;
    }

    private function severity(string $difference, string $assetCode): string
    {
        try {
            $severity = SeverityClassifier::fromConfig()->classify(self::CASE_TYPE, $difference, $assetCode, null, 'WALLET_BALANCE');
        } catch (Throwable) {
            $severity = ReconciliationCase::SEVERITY_HIGH;
        }

        return in_array($severity, [ReconciliationCase::SEVERITY_HIGH, ReconciliationCase::SEVERITY_CRITICAL], true)
            ? $severity
            : ReconciliationCase::SEVERITY_HIGH;
    }

    /** Plain decimal string without trailing fractional zeros ("100.5", "0", "-3"). */
    public static function plain(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return ($value === '' || $value === '-0') ? '0' : $value;
    }

    /** Structured monitoring line for a DRIFT (ids and amounts only). */
    public static function logDrift(array $result): void
    {
        Log::warning('fintech.wallet_ledger_drift', [
            'wallet_id' => $result['wallet_id'],
            'currency' => $result['currency'],
            'ledger_account_id' => $result['ledger_account_id'],
            'operational' => $result['operational'],
            'ledger' => $result['ledger'],
            'difference' => $result['difference'],
            'case_id' => $result['case_id'] ?? null,
        ]);
    }
}
