<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only entry point to wallet-kind rows of balance_holds (Phase 2B-1, O1).
 *
 * The only place besides HoldService and the WalletHold model that knows the physical
 * table name. Never writes: lifecycle writes belong exclusively to HoldService.
 * Legacy ledger-account holds (hold_kind = 'ledger_account') are never returned.
 */
final class HoldStore
{
    public const TABLE = 'balance_holds';

    public const KIND_WALLET = 'wallet';

    /**
     * Query builder over wallet-kind holds. Pass an alias to get "balance_holds as <alias>".
     */
    public static function wallet(?string $alias = null): Builder
    {
        $prefix = $alias ?? self::TABLE;

        return DB::table($alias === null ? self::TABLE : self::TABLE.' as '.$alias)
            ->where($prefix.'.hold_kind', self::KIND_WALLET);
    }
}
