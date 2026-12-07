<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only queries over the existing orders table for rule signals.
 *
 * Raw addresses and raw IPs are used here only transiently, as query predicates. They are never returned,
 * logged or stored: callers receive counts and order uuids only. Read queries only.
 */
class OrderSignals
{
    private const MAX_REFS = 20;

    public function order(string $orderUuid): ?Order
    {
        return Order::query()->where('uuid', $orderUuid)->first();
    }

    /**
     * Orders sharing this order's destination address (including the order itself).
     *
     * @return array{count: int, refs: list<string>}|null null when the order has no destination address
     */
    public function sameDestination(string $orderUuid, ?CarbonInterface $since = null, bool $guestOnly = false): ?array
    {
        $order = $this->order($orderUuid);
        $address = SubjectHasher::normalizeAddress($order?->destination_address);
        if ($order === null || $address === null) {
            return null;
        }

        $query = Order::query()->whereNotNull('destination_address');
        if (str_starts_with($address, '0x')) {
            $query->whereRaw('lower(destination_address) = ?', [$address]);
        } else {
            $query->where('destination_address', $address);
        }
        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }
        if ($guestOnly) {
            $query->whereNull('user_id');
        }

        return $this->summarize($query);
    }

    /**
     * Cancelled orders from the same IPv4 /24 bucket. IPv6 or missing IP: null (signal unavailable).
     *
     * @return array{count: int, refs: list<string>}|null
     */
    public function cancelledInIpBucket(string $orderUuid, ?CarbonInterface $since = null): ?array
    {
        $order = $this->order($orderUuid);
        $prefix = SubjectHasher::ipv4Prefix($order?->created_from_ip);
        if ($order === null || $prefix === null) {
            return null;
        }

        $query = Order::query()
            ->where('status', 'cancelled')
            ->whereRaw('created_from_ip::text like ?', [str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%']);
        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        return $this->summarize($query);
    }

    /** @return array{count: int, refs: list<string>} */
    private function summarize(Builder $query): array
    {
        $count = (clone $query)->count();
        $refs = (clone $query)->orderByDesc('id')->limit(self::MAX_REFS)->pluck('uuid')->map(fn ($u) => (string) $u)->all();

        return ['count' => $count, 'refs' => array_values($refs)];
    }
}
