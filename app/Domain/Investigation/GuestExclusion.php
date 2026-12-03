<?php

declare(strict_types=1);

namespace App\Domain\Investigation;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps Guest Exchange records out of the investigation API (FE-M11).
 *
 * Guest Exchange is a PROTECTED MODULE (INV-GUEST-1). Guest flows live in guest_exchanges and
 * in orders with user_id IS NULL, and are never posted to the ledger. These helpers add
 * defensive predicates so that no row linked to a guest order or a guest-typed reference can
 * leave the investigation API. Exposing guest records would need EXPLICIT OWNER AUTHORIZATION.
 */
final class GuestExclusion
{
    /** Exclude rows whose order_id points at a guest order (orders.user_id IS NULL). */
    public static function byOrderId(Builder $query, string $orderIdColumn): Builder
    {
        return $query->whereNotExists(function ($sub) use ($orderIdColumn): void {
            $sub->select(DB::raw('1'))->from('orders as go')
                ->whereColumn('go.id', $orderIdColumn)
                ->whereNull('go.user_id');
        });
    }

    /**
     * Exclude rows whose polymorphic reference is guest-typed or points at a guest order.
     * Columns are trusted constants supplied by the endpoint classes, never user input.
     */
    public static function byReference(Builder $query, string $typeColumn, string $idColumn, bool $matchOrderUuid = false): Builder
    {
        $query->whereRaw("lower(coalesce({$typeColumn}::text, '')) not like '%guest%'");

        return $query->whereNotExists(function ($sub) use ($typeColumn, $idColumn, $matchOrderUuid): void {
            $sub->select(DB::raw('1'))->from('orders as gr')
                ->whereNull('gr.user_id')
                ->whereRaw("right(lower(coalesce({$typeColumn}::text, '')), 5) = 'order'")
                ->where(function ($m) use ($idColumn, $matchOrderUuid): void {
                    $m->whereRaw("gr.id::text = {$idColumn}::text");
                    if ($matchOrderUuid) {
                        $m->orWhereRaw("gr.uuid::text = {$idColumn}::text");
                    }
                });
        });
    }
}
