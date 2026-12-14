<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use App\Support\Fintech\AuditActivationGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * fintech:withdrawal-holds-rollback-check (Phase 2). READ-ONLY.
 *
 * Exit 1 while any ACTIVE withdrawal hold exists. Run before turning fintech.wallet.holds_enabled
 * off. Lists withdrawal ids with the permitted resolution; never changes anything.
 *
 * REQUIRED operational check (Phase 2B-2, fix 4): exit 0 PASSED (no active withdrawal hold), 1 FAILED
 * (active holds listed), 3 SKIPPED (the wallet-hold storage columns of balance_holds do not exist, so
 * nothing could be checked; never 0 unless --allow-skip).
 * Phase 2B-3: also prints the AUDIT_REQUIRED gate line; gate FAILED (activation flag on while audit is off)
 * makes the outcome FAILED (exit 1). Review R2 (decision A): gate DISABLED (activation flag on, audit off,
 * required_for_activation=false) also makes it FAILED. Gate NOT_APPLICABLE does not change the exit.
 */
class WithdrawalHoldsRollbackCheckCommand extends Command
{
    use ReportsCheckOutcome;

    protected $signature = 'fintech:withdrawal-holds-rollback-check
                            {--allow-skip : Exit 0 instead of 3 when the check is skipped (only for callers that run it on purpose before the hold storage exists)}';

    protected $description = 'Exit 1 while active withdrawal holds exist; lists the permitted resolution per withdrawal (Phase 2). Read-only.';

    public function handle(): int
    {
        // Phase 2B-3 (O6): AUDIT_REQUIRED gate check line. FAILED and (review R2, decision A) DISABLED make the
        // overall outcome FAILED (exit 1); NOT_APPLICABLE (no activation flag on) does not change the exit.
        // Printed after the skip decision so a skip keeps "SKIPPED: <reason>" as its first line.
        $gate = AuditActivationGate::checkLine();
        $gateFailed = AuditActivationGate::failsReadiness($gate);

        if (! Schema::hasColumn('balance_holds', 'hold_kind') || ! Schema::hasColumn('balance_holds', 'reference_key')) {
            if ($gateFailed) {
                $this->error($gate['line']);

                return $this->failed('AUDIT_REQUIRED gate '.$gate['outcome'].'; the hold storage columns do not exist either.');
            }

            return $this->skipped('fintech:withdrawal-holds-rollback-check: the wallet-hold storage columns of balance_holds (hold_kind, reference_key) do not exist; no hold could be checked.');
        }

        $holds = HoldStore::wallet('h')
            ->leftJoin('withdraw_requests as w', DB::raw('w.id::text'), '=', 'h.reference_key')
            ->where('h.reference_type', 'withdraw_request')
            ->whereIn('h.state', WalletHold::ACTIVE_STATES)
            ->orderBy('h.id')
            ->get(['h.id as hold_id', 'h.reference_key as reference_id', 'w.status as withdrawal_status']);

        $gateFailed ? $this->error($gate['line']) : $this->line($gate['line']);

        if ($holds->isEmpty()) {
            $this->info('No active withdrawal holds. Safe to set fintech.wallet.holds_enabled=false.');

            if ($gateFailed) {
                return $this->failed('no active withdrawal hold, but the AUDIT_REQUIRED gate '.$gate['outcome'].' (activation flag on while audit is off).');
            }

            return $this->passed('no active withdrawal hold.');
        }

        // Phase 2B-3 (D2 monitoring): log line only; output and exit unchanged.
        if (! config('fintech.wallet.holds_enabled', false)) {
            Log::critical('fintech.holds.active_while_disabled count='.$holds->count(), ['source' => 'fintech:withdrawal-holds-rollback-check']);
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

        return $this->failed("{$holds->count()} active withdrawal hold(s); do not disable holds yet.");
    }

    private function resolution(?string $status): string
    {
        return match ($status) {
            'pending' => 'approve OR reject (reject releases the hold)',
            null, 'rejected', 'cancelled', 'failed' => 'maker-checker manual release (stranded hold)',
            default => 'hold repair procedure (withdrawal already approved; hold should be SETTLED): fintech:withdrawal-holds-repair <withdrawal_id> dry-run, then a HOLD_REPAIR maker-checker approval (runbook section 8)',
        };
    }
}
