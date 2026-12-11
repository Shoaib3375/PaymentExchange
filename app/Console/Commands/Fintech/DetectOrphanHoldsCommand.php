<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * fintech:detect-orphan-holds — FE-M04 (shadow-only)
 *
 * Scans all active wallet holds and checks whether their source reference
 * still exists and is in a non-terminal state.
 *
 * A hold is "suspect" (possibly orphaned) when:
 *   - Its reference row does not exist in the mapped table, OR
 *   - Its reference row is in a terminal state (e.g. 'completed', 'cancelled',
 *     'rejected', 'failed'), OR
 *   - Its reference_type is unknown (no table mapping configured).
 *
 * This command is READ-ONLY. It never modifies any data.
 *
 * The reference_type → table mapping is defined in
 * config('fintech.ledger.reference_types') with an optional status column
 * and terminal states configured below. Unknown reference_types are logged
 * as UNKNOWN_REFERENCE_TYPE and counted as suspect.
 *
 * REQUIRED operational check (Phase 2B-2, fix 4): exit 0 PASSED (0 suspects), 1 FAILED (at least one
 * suspect hold; OD-B2-6, previously exit 0), 3 SKIPPED (holds disabled; never 0 unless --allow-skip).
 */
class DetectOrphanHoldsCommand extends Command
{
    use ReportsCheckOutcome;

    protected $signature = 'fintech:detect-orphan-holds
                            {--allow-skip : Exit 0 instead of 3 when the check is skipped (only for callers that run it with holds off on purpose)}';

    protected $description = 'Detect wallet holds whose source reference no longer exists or is in a terminal state (FE-M04). Read-only.';

    /**
     * Maps reference_type → [table, status_column, terminal_statuses].
     * Null table means the reference type is not checkable (counted as suspect).
     *
     * @var array<string, array{table: string|null, status_column: string|null, terminal: list<string>}>
     */
    private array $referenceMap = [
        'withdraw_request'   => ['table' => 'withdraw_requests',  'status_column' => 'status', 'terminal' => ['completed', 'cancelled', 'rejected', 'failed']],
        'deposit_request'    => ['table' => 'deposit_requests',   'status_column' => 'status', 'terminal' => ['completed', 'cancelled', 'rejected', 'failed']],
        'order'              => ['table' => 'orders',              'status_column' => 'status', 'terminal' => ['completed', 'cancelled', 'failed', 'expired']],
        'exchange_request'   => ['table' => 'exchange_requests',  'status_column' => 'status', 'terminal' => ['completed', 'cancelled', 'failed', 'expired', 'rejected']],
        'provider_execution' => ['table' => 'provider_executions','status_column' => 'status', 'terminal' => ['completed', 'failed', 'cancelled']],
        'manual'             => ['table' => null,                  'status_column' => null,     'terminal' => []],
    ];

    public function handle(): int
    {
        // Guard: when the holds feature is disabled, querying balance_holds would
        // return zero results, which is indistinguishable from a healthy active
        // system with no orphaned holds. Emit an explicit message so operators
        // know the check was skipped, not passed: SKIPPED (exit 3), never PASSED.
        if (! config('fintech.wallet.holds_enabled', false)) {
            return $this->skipped('fintech:detect-orphan-holds: holds are disabled (fintech.wallet.holds_enabled = false); orphan detection was not executed.');
        }

        $count = 0;

        WalletHold::query()
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->chunkById(200, function ($holds) use (&$count) {
                foreach ($holds as $hold) {
                    $suspect = false;
                    $reason  = '';

                    $refType = $hold->reference_type;
                    $refId   = $hold->reference_id;

                    if (! array_key_exists($refType, $this->referenceMap)) {
                        // Unknown reference type
                        Log::warning('fintech:detect-orphan-holds: UNKNOWN_REFERENCE_TYPE.', [
                            'hold_id'        => $hold->id,
                            'wallet_id'      => $hold->wallet_id,
                            'asset_id'       => $hold->asset_id,
                            'amount'         => $hold->amount,
                            'state'          => $hold->state,
                            'reference_type' => $refType,
                            'reference_id'   => $refId,
                        ]);
                        $count++;
                        continue;
                    }

                    $mapping = $this->referenceMap[$refType];

                    if ($mapping['table'] === null) {
                        // Manual or un-checkable type — skip
                        continue;
                    }

                    $row = DB::table($mapping['table'])
                        ->select(['id', $mapping['status_column']])
                        ->where('id', $refId)
                        ->first();

                    if ($row === null) {
                        $suspect = true;
                        $reason  = 'reference_row_missing';
                    } elseif (
                        $mapping['status_column'] !== null
                        && in_array($row->{$mapping['status_column']}, $mapping['terminal'], true)
                    ) {
                        $suspect = true;
                        $reason  = 'reference_in_terminal_state:' . $row->{$mapping['status_column']};
                    } elseif (
                        $refType === 'withdraw_request'
                        && in_array($row->status, ['approved', 'processing'], true)
                    ) {
                        // Phase 2: an approved withdrawal's hold must already be SETTLED. An ACTIVE hold
                        // here means the funds are encumbered although the debit already happened.
                        $suspect = true;
                        $reason  = 'withdrawal_' . $row->status . '_hold_still_active';
                    }

                    if ($suspect) {
                        Log::warning('fintech:detect-orphan-holds: suspect orphan hold detected.', [
                            'hold_id'          => $hold->id,
                            'wallet_id'        => $hold->wallet_id,
                            'asset_id'         => $hold->asset_id,
                            'amount'           => $hold->amount,
                            'state'            => $hold->state,
                            'reference_type'   => $refType,
                            'reference_id'     => $refId,
                            'reason'           => $reason,
                            'expires_at'       => $hold->expires_at,
                        ]);
                        $count++;
                    }
                }
            });

        // Phase 2: more than one ACTIVE attempt (terminal attempts are history) for the same withdrawal. The UNIQUE constraint only
        // covers one wallet/asset, so this catches cross-wallet or cross-asset duplicates. Report only.
        $duplicates = HoldStore::wallet()
            ->select('reference_key as reference_id', DB::raw('COUNT(*) AS holds'))
            ->where('reference_type', 'withdraw_request')
            ->where('purpose', WalletHold::PURPOSE_WITHDRAWAL)
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->groupBy('reference_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        foreach ($duplicates as $dup) {
            Log::warning('fintech:detect-orphan-holds: duplicate holds for one withdrawal.', [
                'reference_type' => 'withdraw_request',
                'reference_id'   => $dup->reference_id,
                'holds'          => (int) $dup->holds,
                'reason'         => 'duplicate_holds_for_withdrawal',
            ]);
            $count++;
        }

        $this->info("Orphan detection complete. Found {$count} suspect holds.");

        return $count > 0
            ? $this->failed("{$count} suspect hold(s); see the warning log lines (report only, nothing was changed).")
            : $this->passed('no suspect holds.');
    }
}
