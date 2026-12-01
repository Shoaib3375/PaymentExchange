<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M08 — ProviderApiLogSource.
 *
 * Fetches provider HTTP responses from provider_responses (the M06 equivalent
 * of "provider_api_logs"). Used for parity checks — e.g. "execution exists
 * but no response was recorded".
 *
 * Amount is set to '0.00000000' because provider_responses does not contain
 * financial amounts directly — it is an HTTP evidence log.
 *
 * Direction: 'response' direction records are CR (inbound from provider),
 * 'request' direction are DR (outbound to provider), unknown defaults to CR.
 *
 * No PII: request_body_redacted and response_body_redacted are excluded from
 * metadata (they are redacted by M06 middleware but still potentially sensitive).
 * Only structural fields are included.
 */
final class ProviderApiLogSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'provider_api_log';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        try {
            $query = DB::table('provider_responses as pr')
                ->select([
                    'pr.id',
                    'pr.uuid',
                    'pr.provider_id',
                    'pr.order_id',
                    'pr.provider_execution_id',
                    'pr.direction',
                    'pr.operation',
                    'pr.http_status',
                    'pr.is_error',
                    'pr.recorded_at',
                ])
                ->where('pr.recorded_at', '>=', $range->from)
                ->where('pr.recorded_at', '<', $range->to)
                ->orderBy('pr.recorded_at', 'asc');

            $rows    = $query->get();
            $records = [];

            foreach ($rows as $row) {
                $direction = match ($row->direction ?? '') {
                    'response' => 'CR',  // inbound from provider
                    'request'  => 'DR',  // outbound to provider
                    default    => 'CR',
                };

                $records[] = new ReconciliationRecord(
                    source:    self::SOURCE_NAME,
                    sourceRef: 'provider_response:' . $row->id,
                    amount:    '0.00000000',  // no monetary amount in this source
                    assetCode: 'UNKNOWN',
                    direction: $direction,
                    status:    $row->is_error ? 'error' : 'success',
                    timestamp: \Carbon\Carbon::parse($row->recorded_at),
                    metadata:  [
                        'provider_id'           => $row->provider_id,
                        'order_id'              => $row->order_id,
                        'provider_execution_id' => $row->provider_execution_id,
                        'operation'             => $row->operation,
                        'http_status'           => $row->http_status,
                        'is_error'              => $row->is_error,
                        // No request/response body — even redacted versions may be sensitive
                    ],
                );
            }

            return $records;
        } catch (\Throwable $e) {
            Log::error('ReconciliationSource[provider_api_log] fetch failed', [
                'error' => $e->getMessage(),
                'range_from' => $range->from->toIso8601String(),
                'range_to'   => $range->to->toIso8601String(),
            ]);

            return [];
        }
    }
}
