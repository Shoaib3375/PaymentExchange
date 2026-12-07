<?php

declare(strict_types=1);

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Guest-order reconciliation source (Part C). Strictly read-only.
 *
 * One record per guest order (orders.user_id IS NULL) created inside the range. No authenticated user is
 * needed: orders are identified by their uuid. The record carries the evidence the detector compares:
 * provider reference, deposits (tx hash, expected vs received), payouts (verification state), webhook
 * events (by provider event id) and unmatched deposits for the order's address.
 *
 * Amount = the order's sell amount (decimal string, never a float). Direction CR (funds in).
 *
 * No PII: no guest email, no destination, refund or deposit address, no guest token. Only opaque ids,
 * uuids, tx hashes and provider references, which existing sources already store.
 *
 * Lives outside the guest-only file list of the architecture guard on purpose: it is reconciliation code.
 */
final class GuestOrderSource implements ReconciliationSourceInterface
{
    public const SOURCE_NAME = 'guest_order';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    public function fetch(DateRange $range, array $filters = []): array
    {
        $query = DB::table('orders as o')
            ->leftJoin('currencies as sc', 'sc.id', '=', 'o.sell_currency_id')
            ->leftJoin('currencies as bc', 'bc.id', '=', 'o.buy_currency_id')
            ->leftJoin('networks as sn', 'sn.id', '=', 'o.sell_network_id')
            ->leftJoin('networks as bn', 'bn.id', '=', 'o.buy_network_id')
            ->leftJoin('liquidity_providers as lp', 'lp.id', '=', 'o.provider_id')
            ->whereNull('o.user_id')
            ->where('o.created_at', '>=', $range->from)
            ->where('o.created_at', '<', $range->to)
            ->orderBy('o.id')
            ->select([
                'o.id', 'o.uuid', 'o.status', 'o.sell_amount', 'o.buy_amount', 'o.deposit_address',
                'o.provider_execution_id', 'o.manual_review_reason', 'o.manual_review_at',
                'o.created_at', 'o.updated_at', 'o.completed_at',
                'sc.code as sell_asset', 'bc.code as buy_asset',
                'sn.identifier as sell_network', 'bn.identifier as buy_network',
                'lp.identifier as provider',
            ]);

        if (isset($filters['asset_code'])) {
            $query->where('sc.code', $filters['asset_code']);
        }
        if (isset($filters['limit'])) {
            $query->limit((int) $filters['limit']);
        }

        $orders = $query->get();
        if ($orders->isEmpty()) {
            return [];
        }

        $ids = $orders->pluck('id')->all();
        $addresses = $orders->pluck('deposit_address')->filter()->unique()->values()->all();

        $deposits = DB::table('blockchain_deposits')->whereIn('order_id', $ids)->orderBy('id')
            ->get(['id', 'order_id', 'tx_hash', 'network_identifier', 'currency_code', 'status', 'expected_amount',
                'received_amount', 'amount_difference', 'detected_at', 'confirmed_at', 'created_at'])
            ->groupBy('order_id');

        $payouts = DB::table('blockchain_payouts')->whereIn('order_id', $ids)->orderBy('id')
            ->get(['id', 'order_id', 'tx_hash', 'network_identifier', 'currency_code', 'status', 'expected_amount',
                'received_amount', 'amount_difference', 'address_verified', 'network_verified', 'currency_verified',
                'amount_verified', 'confirmations_verified', 'created_at', 'verified_at'])
            ->groupBy('order_id');

        $webhooks = DB::table('webhook_events')->whereIn('order_id', $ids)->orderBy('id')
            ->get(['order_id', 'provider_event_id', 'event_type', 'status', 'processing_status', 'created_at'])
            ->groupBy('order_id');

        // Unmatched deposits are linked by order_id or by the order's deposit address. The address is used
        // only for the lookup and never leaves this method.
        $unmatched = DB::table('unmatched_deposits')
            ->where(function ($q) use ($ids, $addresses) {
                $q->whereIn('order_id', $ids);
                if ($addresses !== []) {
                    $q->orWhereIn('deposit_address', $addresses);
                }
            })
            ->get(['order_id', 'deposit_address', 'tx_hash', 'network_identifier', 'received_amount', 'reason', 'created_at']);

        $records = [];
        foreach ($orders as $o) {
            $own = $unmatched->filter(fn ($u) => ($u->order_id !== null && (int) $u->order_id === (int) $o->id)
                || ($o->deposit_address !== null && $u->deposit_address === $o->deposit_address));

            $records[] = new ReconciliationRecord(
                source: self::SOURCE_NAME,
                sourceRef: 'guest_order:'.$o->uuid,
                amount: (string) $o->sell_amount,
                assetCode: (string) ($o->sell_asset ?? ''),
                direction: 'CR',
                status: (string) $o->status,
                timestamp: Carbon::parse($o->created_at),
                metadata: [
                    'order_id' => (int) $o->id,
                    'order_uuid' => (string) $o->uuid,
                    'order_status' => (string) $o->status,
                    'provider' => $o->provider,
                    'provider_execution_id' => $o->provider_execution_id,
                    'sell_asset' => $o->sell_asset,
                    'sell_network' => $o->sell_network,
                    'buy_asset' => $o->buy_asset,
                    'buy_network' => $o->buy_network,
                    'sell_amount' => (string) $o->sell_amount,
                    'buy_amount' => (string) $o->buy_amount,
                    'created_at' => $this->iso($o->created_at),
                    'updated_at' => $this->iso($o->updated_at),
                    'completed_at' => $this->iso($o->completed_at),
                    'manual_review_reason' => $o->manual_review_reason,
                    'manual_review_at' => $this->iso($o->manual_review_at),
                    'deposits' => ($deposits[$o->id] ?? collect())->map(fn ($d) => [
                        'id' => (int) $d->id,
                        'tx_hash' => $d->tx_hash,
                        'network' => $d->network_identifier,
                        'asset' => $d->currency_code,
                        'status' => $d->status,
                        'expected_amount' => $this->dec($d->expected_amount),
                        'received_amount' => $this->dec($d->received_amount),
                        'amount_difference' => $this->dec($d->amount_difference),
                        'at' => $this->iso($d->confirmed_at ?? $d->detected_at ?? $d->created_at),
                    ])->values()->all(),
                    'payouts' => ($payouts[$o->id] ?? collect())->map(fn ($p) => [
                        'id' => (int) $p->id,
                        'tx_hash' => $p->tx_hash,
                        'network' => $p->network_identifier,
                        'asset' => $p->currency_code,
                        'status' => $p->status,
                        'expected_amount' => $this->dec($p->expected_amount),
                        'received_amount' => $this->dec($p->received_amount),
                        'amount_difference' => $this->dec($p->amount_difference),
                        'address_verified' => $p->address_verified,
                        'network_verified' => $p->network_verified,
                        'currency_verified' => $p->currency_verified,
                        'amount_verified' => $p->amount_verified,
                        'confirmations_verified' => $p->confirmations_verified,
                        'at' => $this->iso($p->verified_at ?? $p->created_at),
                    ])->values()->all(),
                    'webhooks' => ($webhooks[$o->id] ?? collect())->map(fn ($w) => [
                        'provider_event_id' => $w->provider_event_id,
                        'event_type' => $w->event_type,
                        'status' => $w->status,
                        'processing_status' => $w->processing_status,
                    ])->values()->all(),
                    'unmatched_deposits' => $own->map(fn ($u) => [
                        'tx_hash' => $u->tx_hash,
                        'network' => $u->network_identifier,
                        'received_amount' => $u->received_amount,
                        'reason' => $u->reason,
                    ])->values()->all(),
                ],
            );
        }

        return $records;
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }

    private function dec(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
