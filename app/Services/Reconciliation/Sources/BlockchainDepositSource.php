<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M08 — BlockchainDepositSource.
 *
 * Returns confirmed blockchain deposits (blockchain_deposits.status = 'confirmed')
 * confirmed within the date range. Direction: CR (funds received).
 *
 * No PII: deposit_address is excluded from metadata (it may be a wallet address
 * linked to a user). tx_hash and block metadata are included as evidence.
 */
final class BlockchainDepositSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'blockchain_deposit';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        try {
            $query = DB::table('blockchain_deposits as bd')
                ->select([
                    'bd.id',
                    'bd.tx_hash',
                    'bd.network_identifier',
                    'bd.currency_code',
                    'bd.received_amount',
                    'bd.expected_amount',
                    'bd.status',
                    'bd.order_id',
                    'bd.confirmed_at',
                    'bd.block_number',
                    'bd.evidence_block_height',
                    'bd.evidence_source',
                ])
                ->where('bd.confirmed_at', '>=', $range->from)
                ->where('bd.confirmed_at', '<', $range->to)
                ->where('bd.status', 'confirmed')
                ->orderBy('bd.confirmed_at', 'asc');

            if (isset($filters['asset_code'])) {
                $query->where('bd.currency_code', $filters['asset_code']);
            }

            $rows    = $query->get();
            $records = [];

            foreach ($rows as $row) {
                $amount = (string) ($row->received_amount ?? $row->expected_amount ?? '0');

                $records[] = new ReconciliationRecord(
                    source:    self::SOURCE_NAME,
                    sourceRef: 'blockchain_deposit:' . $row->id,
                    amount:    $amount,
                    assetCode: $row->currency_code,
                    direction: 'CR',  // funds received
                    status:    $row->status,
                    timestamp: \Carbon\Carbon::parse($row->confirmed_at),
                    metadata:  [
                        'tx_hash'              => $row->tx_hash,
                        'network_identifier'   => $row->network_identifier,
                        'block_number'         => $row->block_number,
                        'evidence_block_height'=> $row->evidence_block_height,
                        'evidence_source'      => $row->evidence_source,
                        'order_id'             => $row->order_id,
                        // No deposit_address (privacy), no from_address
                    ],
                );
            }

            return $records;
        } catch (\Throwable $e) {
            Log::error('ReconciliationSource[blockchain_deposit] fetch failed', [
                'error' => $e->getMessage(),
                'range_from' => $range->from->toIso8601String(),
                'range_to'   => $range->to->toIso8601String(),
            ]);

            return [];
        }
    }
}
