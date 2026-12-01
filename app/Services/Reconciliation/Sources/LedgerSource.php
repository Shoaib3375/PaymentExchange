<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M08 — LedgerSource.
 *
 * Fetches all ledger_postings in the date range, keyed by journal_entries.booked_at.
 * Direction: debit > 0 → DR, credit > 0 → CR.
 *
 * PII: dim_user_id is an integer ID — not PII. No email or name in metadata.
 */
final class LedgerSource implements ReconciliationSourceInterface
{
    private const CHUNK_SIZE = 500;
    private const SOURCE_NAME = 'ledger';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        try {
            $records = [];

            $query = DB::table('ledger_postings as lp')
                ->join('journal_entries as je', 'je.id', '=', 'lp.journal_entry_id')
                ->join('currencies as c', 'c.id', '=', 'lp.currency_id')
                ->select([
                    'lp.id',
                    'lp.debit',
                    'lp.credit',
                    'lp.currency_id',
                    'lp.journal_entry_id',
                    'lp.dim_user_id',
                    'lp.line_no',
                    'je.booked_at',
                    'je.engine',
                    'je.entry_kind',
                    'je.reference_type',
                    'je.reference_id',
                    'c.code as asset_code',
                ])
                ->where('je.booked_at', '>=', $range->from)
                ->where('je.booked_at', '<', $range->to)
                ->where('je.engine', 'v2')
                ->orderBy('je.booked_at', 'asc')
                ->orderBy('lp.id', 'asc');

            if (isset($filters['asset_code'])) {
                $query->where('c.code', $filters['asset_code']);
            }
            if (isset($filters['currency_id'])) {
                $query->where('lp.currency_id', $filters['currency_id']);
            }

            $query->chunk(self::CHUNK_SIZE, function ($rows) use (&$records) {
                foreach ($rows as $row) {
                    // Determine direction and amount from debit/credit columns
                    $debit  = (string) ($row->debit  ?? '0');
                    $credit = (string) ($row->credit ?? '0');

                    if (bccomp($debit, '0', 8) > 0) {
                        $direction = 'DR';
                        $amount    = $debit;
                    } elseif (bccomp($credit, '0', 8) > 0) {
                        $direction = 'CR';
                        $amount    = $credit;
                    } else {
                        // Zero-amount posting — include as DR for completeness
                        $direction = 'DR';
                        $amount    = '0.00000000';
                    }

                    $records[] = new ReconciliationRecord(
                        source:    self::SOURCE_NAME,
                        sourceRef: 'ledger_posting:' . $row->id,
                        amount:    $amount,
                        assetCode: $row->asset_code,
                        direction: $direction,
                        status:    'posted',
                        timestamp: \Carbon\Carbon::parse($row->booked_at),
                        metadata:  [
                            'journal_entry_id'  => $row->journal_entry_id,
                            'entry_kind'        => $row->entry_kind,
                            'reference_type'    => $row->reference_type,
                            'reference_id'      => $row->reference_id,
                            'line_no'           => $row->line_no,
                            'dim_user_id'       => $row->dim_user_id,
                            // No email, name, phone, address — only IDs
                        ],
                    );
                }
            });

            return $records;
        } catch (\Throwable $e) {
            Log::error('ReconciliationSource[ledger] fetch failed', [
                'error' => $e->getMessage(),
                'range_from' => $range->from->toIso8601String(),
                'range_to'   => $range->to->toIso8601String(),
            ]);

            return [];
        }
    }
}
