<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use App\Support\Fintech\AuditActivationGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * fintech:withdrawal-holds-status (Phase 2). READ-ONLY, PII-free: counts and ids only.
 *
 * Reports the two withdrawal populations separately:
 *   hold-backed = withdraw_requests.funds_reserved_at IS NOT NULL (funds were reserved at submission)
 *   legacy      = funds_reserved_at IS NULL (old workflow: debit at approval, never backfilled)
 */
class WithdrawalHoldsStatusCommand extends Command
{
    protected $signature = 'fintech:withdrawal-holds-status';

    protected $description = 'Report hold-backed vs legacy withdrawals, active withdrawal holds and orphans (Phase 2). Read-only.';

    private const STATUSES = ['pending', 'approved', 'processing', 'completed', 'rejected'];

    public function handle(): int
    {
        $this->info('Withdrawal holds status (read-only)');
        $this->line('holds_enabled='.(config('fintech.wallet.holds_enabled', false) ? 'true' : 'false')
            .' withdrawal_holds.enabled='.(config('fintech.wallet.withdrawal_holds.enabled', false) ? 'true' : 'false'));
        // Phase 2B-3 (O6): informational here (status is not an outcome-convention command; exit unchanged).
        $this->line(AuditActivationGate::checkLine()['line']);

        $rows = [];
        foreach (['hold_backed' => true, 'legacy' => false] as $label => $backed) {
            $counts = DB::table('withdraw_requests')
                ->select('status', DB::raw('COUNT(*) AS n'))
                ->when($backed, fn ($q) => $q->whereNotNull('funds_reserved_at'), fn ($q) => $q->whereNull('funds_reserved_at'))
                ->groupBy('status')
                ->pluck('n', 'status');
            $row = [$label];
            foreach (self::STATUSES as $s) {
                $row[] = (int) ($counts[$s] ?? 0);
            }
            $rows[] = $row;
        }
        $this->table(array_merge(['population'], self::STATUSES), $rows);

        $active = HoldStore::wallet()
            ->where('reference_type', 'withdraw_request')
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->count();
        $this->line("active_withdrawal_holds={$active}");
        // Phase 2B-3 (D2 monitoring): active holds while the master switch is off are stranded funds
        // (the spending guard ignores them). Log line only; output and exit unchanged.
        if ($active > 0 && ! config('fintech.wallet.holds_enabled', false)) {
            Log::critical('fintech.holds.active_while_disabled count='.$active, ['source' => 'fintech:withdrawal-holds-status']);
        }

        $expiredPending = HoldStore::wallet('h')
            ->join('withdraw_requests as w', DB::raw('w.id::text'), '=', 'h.reference_key')
            ->where('h.reference_type', 'withdraw_request')
            ->where('w.status', 'pending')
            ->where(function ($q) {
                $q->where('h.state', WalletHold::STATE_EXPIRED)
                    ->orWhere(fn ($q2) => $q2->whereIn('h.state', WalletHold::ACTIVE_STATES)->where('h.expires_at', '<=', now()));
            })
            ->pluck('w.id')
            ->all();
        $this->line('expired_holds_on_pending_withdrawals='.count($expiredPending).($expiredPending ? ' ids='.implode(',', $expiredPending) : ''));

        $orphans = HoldStore::wallet('h')
            ->where('h.reference_type', 'withdraw_request')
            ->whereIn('h.state', WalletHold::ACTIVE_STATES)
            ->where(function ($q) {
                $q->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('withdraw_requests as w')->whereRaw('w.id::text = h.reference_key'))
                    ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('withdraw_requests as w')->whereRaw('w.id::text = h.reference_key')
                        ->whereIn('w.status', ['rejected', 'cancelled', 'failed', 'approved', 'processing', 'completed']));
            })
            ->pluck('h.id')
            ->all();
        $this->line('orphan_active_holds='.count($orphans).($orphans ? ' hold_ids='.implode(',', $orphans) : ''));

        $missing = DB::table('withdraw_requests as w')
            ->whereNotNull('w.funds_reserved_at')
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('balance_holds as h')->where('h.hold_kind', 'wallet')
                ->where('h.reference_type', 'withdraw_request')->whereRaw('h.reference_key = w.id::text'))
            ->pluck('w.id')
            ->all();
        $this->line('hold_backed_without_hold='.count($missing).($missing ? ' withdrawal_ids='.implode(',', $missing) : ''));

        return 0;
    }
}
