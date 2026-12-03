<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M08 — WebhookEventSource.
 *
 * Fetches webhook_events for parity checks — e.g. "webhook received but
 * never processed" or "webhook processed but no matching order state change".
 *
 * Amount is '0.00000000' because webhook_events does not carry financial
 * amounts directly (the payload might, but we do NOT read payload or raw_body
 * per the PII/sensitivity constraint).
 *
 * No PII: payload, raw_body, ip_address, and received_ip are excluded from
 * metadata. Only structural/status fields are included.
 */
final class WebhookEventSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'webhook_event';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        try {
            $query = DB::table('webhook_events as we')
                ->select([
                    'we.id',
                    'we.uuid',
                    'we.provider_id',
                    'we.event_type',
                    'we.status',
                    'we.order_id',
                    'we.processing_status',
                    'we.attempt_count',
                    'we.created_at',
                    'we.processed_at',
                ])
                ->where('we.created_at', '>=', $range->from)
                ->where('we.created_at', '<', $range->to)
                ->orderBy('we.created_at', 'asc');

            if (isset($filters['provider_id'])) {
                $query->where('we.provider_id', $filters['provider_id']);
            }

            $rows    = $query->get();
            $records = [];

            foreach ($rows as $row) {
                $records[] = new ReconciliationRecord(
                    source:    self::SOURCE_NAME,
                    sourceRef: 'webhook_event:' . $row->id,
                    amount:    '0.00000000',
                    assetCode: 'UNKNOWN',
                    direction: 'CR',  // webhooks are inbound
                    status:    $row->processing_status ?? $row->status ?? 'unknown',
                    timestamp: \Carbon\Carbon::parse($row->created_at),
                    metadata:  [
                        'event_type'        => $row->event_type,
                        'status'            => $row->status,
                        'processing_status' => $row->processing_status,
                        'provider_id'       => $row->provider_id,
                        'order_id'          => $row->order_id,
                        'attempt_count'     => $row->attempt_count,
                        'processed_at'      => $row->processed_at,
                        // No payload, raw_body, ip_address, received_ip
                    ],
                );
            }

            return $records;
        } catch (\Throwable $e) {
            Log::error('ReconciliationSource[webhook_event] fetch failed', [
                'error' => $e->getMessage(),
                'range_from' => $range->from->toIso8601String(),
                'range_to'   => $range->to->toIso8601String(),
            ]);

            return [];
        }
    }
}
