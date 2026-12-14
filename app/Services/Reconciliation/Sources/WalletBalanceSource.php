<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M08 — WalletBalanceSource.
 *
 * Returns one record per non-guest wallet representing its current balance
 * position. Wallets with user_id = NULL (guest wallets) are excluded because
 * they carry no custodial balance.
 *
 * Direction: CR — wallet balances are liability positions (the platform owes
 * the user this amount).
 *
 * No PII: user_id is stored as an integer ID only.
 */
final class WalletBalanceSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'wallet';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        try {
            $query = DB::table('wallets as w')
                ->join('currencies as c', 'c.id', '=', 'w.currency_id')
                ->leftJoin('balance_holds as wh', function ($join) use ($range) {
                    $join->on('wh.wallet_id', '=', 'w.id')
                        ->where('wh.hold_kind', 'wallet')
                        ->whereIn('wh.state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])
                        ->where('wh.created_at', '<', $range->to);
                })
                ->select([
                    'w.id',
                    'w.user_id',
                    'w.currency_id',
                    'w.balance',
                    'w.frozen_balance',
                    'w.pending_balance',
                    'w.status',
                    'c.code as asset_code',
                    DB::raw("COALESCE(SUM(wh.amount::numeric - wh.settled_amount::numeric), '0') as holds_sum"),
                ])
                ->whereNotNull('w.user_id')   // exclude guest wallets
                ->groupBy('w.id', 'w.user_id', 'w.currency_id', 'w.balance', 'w.frozen_balance', 'w.pending_balance', 'w.status', 'c.code')
                ->orderBy('w.id');

            if (isset($filters['asset_code'])) {
                $query->where('c.code', $filters['asset_code']);
            }
            if (isset($filters['currency_id'])) {
                $query->where('w.currency_id', $filters['currency_id']);
            }

            $rows    = $query->get();
            $records = [];

            foreach ($rows as $row) {
                $balance = (string) ($row->balance ?? '0');

                $records[] = new ReconciliationRecord(
                    source:    self::SOURCE_NAME,
                    sourceRef: 'wallet:' . $row->id,
                    amount:    $balance,
                    assetCode: $row->asset_code,
                    direction: 'CR',   // liability position
                    status:    $row->status ?? 'active',
                    timestamp: $range->to,
                    metadata:  [
                        'wallet_id'       => $row->id,
                        'user_id'         => $row->user_id,
                        'frozen_balance'  => (string) ($row->frozen_balance ?? '0'),
                        'pending_balance' => (string) ($row->pending_balance ?? '0'),
                        'holds_sum'       => (string) ($row->holds_sum ?? '0'),
                        // No email, name, phone — only IDs and amounts
                    ],
                );
            }

            return $records;
        } catch (\Throwable $e) {
            Log::error('ReconciliationSource[wallet] fetch failed', [
                'error' => $e->getMessage(),
                'range_from' => $range->from->toIso8601String(),
                'range_to'   => $range->to->toIso8601String(),
            ]);

            return [];
        }
    }
}
