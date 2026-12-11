<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * fintech:withdrawal-holds-rollback-check (Phase 2). READ-ONLY.
 *
 * Exit 1 while any ACTIVE withdrawal hold exists. Run before turning fintech.wallet.holds_enabled
 * off. Lists withdrawal ids with the permitted resolution; never changes anything.
 */
class WithdrawalHoldsRollbackCheckCommand extends Command
{
    protected $signature = 'fintech:withdrawal-holds-rollback-check';

    protected $description = 'Exit 1 while active withdrawal holds exist; lists the permitted resolution per withdrawal (Phase 2). Read-only.';

    public function handle(): int
    {
        $holds = HoldStore::wallet('h')
            ->leftJoin('withdraw_requests as w', DB::raw('w.id::text'), '=', 'h.reference_key')
            ->where('h.reference_type', 'withdraw_request')
            ->whereIn('h.state', WalletHold::ACTIVE_STATES)
            ->orderBy('h.id')
            ->get(['h.id as hold_id', 'h.reference_key as reference_id', 'w.status as withdrawal_status']);

        if ($holds->isEmpty()) {
            $this->info('No active withdrawal holds. Safe to set fintech.wallet.holds_enabled=false.');

            return 0;
        }

        $this->error("{$holds->count()} active withdrawal hold(s) must be resolved before disabling holds:");
        foreach ($holds as $h) {
            $this->line(sprintf(
                'withdrawal_id=%s hold_id=%d withdrawal_status=%s resolution=%s',
                $h->reference_id,
                $h->hold_id,
                $h->withdrawal_status ?? 'MISSING',
                $this->resolution($h->withdrawal_status),
            ));
        }

        return 1;
    }

    private function resolution(?string $status): string
    {
        return match ($status) {
            'pending' => 'approve OR reject (reject releases the hold)',
            null, 'rejected', 'cancelled', 'failed' => 'maker-checker manual release (stranded hold)',
            default => 'finance investigation (withdrawal already approved; hold should be SETTLED)',
        };
    }
}
