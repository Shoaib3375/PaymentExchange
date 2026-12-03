<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M08 — BlockchainPayoutSource.
 *
 * Returns confirmed blockchain payouts (blockchain_payouts.status = 'confirmed')
 * confirmed within the date range. Direction: DR (funds sent out).
 *
 * No PII: payout_address and expected_address are excluded from metadata.
 * tx_hash and block metadata are included as evidence.
 */
final class BlockchainPayoutSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'blockchain_payout';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        try {
            $query = DB::table('blockchain_payouts as bp')
                ->select([
                    'bp.id',
                    'bp.tx_hash',
                    'bp.network_identifier',
                    'bp.currency_code',
                    'bp.received_amount',
                    'bp.expected_amount',
                    'bp.status',
                    'bp.order_id',
                    'bp.verified_at',
                    'bp.block_number',
                    'bp.evidence_block_height',
                    'bp.evidence_source',
                    'bp.created_at',
                ])
                ->where(function ($q) use ($range) {
                    // Use verified_at if available, fall back to created_at
                    $q->where(function ($inner) use ($range) {
                        $inner->whereNotNull('bp.verified_at')
                            ->where('bp.verified_at', '>=', $range->from)
                            ->where('bp.verified_at', '<', $range->to);
                    })->orWhere(function ($inner) use ($range) {
                        $inner->whereNull('bp.verified_at')
                            ->where('bp.created_at', '>=', $range->from)
                            ->where('bp.created_at', '<', $range->to);
                    });
                })
                ->where('bp.status', 'confirmed')
                ->orderBy('bp.created_at', 'asc');

            if (isset($filters['asset_code'])) {
                $query->where('bp.currency_code', $filters['asset_code']);
            }

            $rows    = $query->get();
            $records = [];

            foreach ($rows as $row) {
                $amount    = (string) ($row->received_amount ?? $row->expected_amount ?? '0');
                $timestamp = $row->verified_at
                    ? \Carbon\Carbon::parse($row->verified_at)
                    : \Carbon\Carbon::parse($row->created_at);

                $records[] = new ReconciliationRecord(
                    source:    self::SOURCE_NAME,
                    sourceRef: 'blockchain_payout:' . $row->id,
                    amount:    $amount,
                    assetCode: $row->currency_code,
                    direction: 'DR',  // funds sent out
                    status:    $row->status,
                    timestamp: $timestamp,
                    metadata:  [
                        'tx_hash'              => $row->tx_hash,
                        'network_identifier'   => $row->network_identifier,
                        'block_number'         => $row->block_number,
                        'evidence_block_height'=> $row->evidence_block_height,
                        'evidence_source'      => $row->evidence_source,
                        'order_id'             => $row->order_id,
                        // No payout_address or expected_address
                    ],
                );
            }

            return $records;
        } catch (\Throwable $e) {
            Log::error('ReconciliationSource[blockchain_payout] fetch failed', [
                'error' => $e->getMessage(),
                'range_from' => $range->from->toIso8601String(),
                'range_to'   => $range->to->toIso8601String(),
            ]);

            return [];
        }
    }
}
