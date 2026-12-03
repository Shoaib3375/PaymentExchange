<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Domain\Investigation\OpaqueId;
use App\Http\Resources\Investigation\WalletMovementResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** FE-M11.1: GET wallet-movements[/{id}] (wallet_transactions). Read-only. */
class WalletMovementController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return WalletMovementResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('wallet_transactions as t')
            ->join('wallets as w', 'w.id', '=', 't.wallet_id')
            ->leftJoin('currencies as c', 'c.id', '=', 'w.currency_id')
            ->select([
                't.id', 't.wallet_id', 'w.user_id', 'c.code as currency_code', 't.type', 't.amount',
                't.balance_after', 't.reference_type', 't.reference_id', 't.created_by', 't.created_at',
            ]);

        $this->joinReferenceOrder($q, 't.reference_type', 't.reference_id');

        return GuestExclusion::byReference($q, 't.reference_type', 't.reference_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('t.id');
    }

    protected function dateColumn(): string
    {
        return 't.created_at';
    }

    protected function filters(): array
    {
        return [
            'wallet_id'      => $this->opaque('t.wallet_id', 'wallet'),
            'user_id'        => $this->opaque('w.user_id', 'user'),
            'currency'       => $this->eq('c.code', 'string|max:20'),
            'type'           => $this->eq('t.type', 'string|max:40'),
            'reference_type' => $this->eq('t.reference_type', 'string|max:64'),
            'order_id'       => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('ro.uuid', $v)],
        ];
    }

    protected function find(string $id): ?object
    {
        $pk = OpaqueId::decode('wallet_transaction', $id);

        return $pk === null ? null : $this->query()->where('t.id', $pk)->first();
    }
}
