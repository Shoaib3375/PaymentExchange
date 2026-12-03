<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Domain\Investigation\OpaqueId;
use App\Http\Resources\Investigation\ReservationResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** FE-M11.1: GET wallet-holds[/{id}] (wallet_holds, fund reservations). Read-only. */
class WalletHoldController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return ReservationResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('wallet_holds as h')
            ->leftJoin('currencies as c', 'c.id', '=', 'h.asset_id')
            ->select([
                'h.id', 'h.wallet_id', 'h.user_id', 'c.code as asset_code', 'h.amount', 'h.settled_amount',
                'h.purpose', 'h.reference_type', 'h.reference_id', 'h.state', 'h.released_reason',
                'h.expires_at', 'h.settled_at', 'h.released_at', 'h.created_at',
            ]);

        $this->joinReferenceOrder($q, 'h.reference_type', 'h.reference_id');

        return GuestExclusion::byReference($q, 'h.reference_type', 'h.reference_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('h.id');
    }

    protected function dateColumn(): string
    {
        return 'h.created_at';
    }

    protected function filters(): array
    {
        return [
            'wallet_id'      => $this->opaque('h.wallet_id', 'wallet'),
            'user_id'        => $this->opaque('h.user_id', 'user'),
            'state'          => $this->eq('h.state', 'string|max:32'),
            'purpose'        => $this->eq('h.purpose', 'string|max:64'),
            'reference_type' => $this->eq('h.reference_type', 'string|max:64'),
            'order_id'       => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('ro.uuid', $v)],
        ];
    }

    protected function find(string $id): ?object
    {
        $pk = OpaqueId::decode('wallet_hold', $id);

        return $pk === null ? null : $this->query()->where('h.id', $pk)->first();
    }
}
