<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Exceptions\Fintech\AuditRequiredException;
use App\Exceptions\Fintech\AuditUnavailableException;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * fintech:expire-holds — FE-M04 (shadow-only)
 *
 * Expires wallet holds whose expires_at timestamp has passed and whose
 * state is still PENDING or RESERVED.
 *
 * The command is idempotent: re-running after all candidates have been
 * expired finds no rows and reports "Expired 0 holds".
 *
 * --dry-run prints candidate hold ids without making changes.
 *
 * Schedule: every 15 minutes (registered in routes/console.php with --allow-skip, so the scheduler
 * keeps exit 0 while holds are off).
 *
 * Exit codes (Phase 2B-2, fix 4): 0 ran (including "Expired 0 holds"), 3 SKIPPED (holds disabled;
 * previously exit 0). --allow-skip turns 3 into 0.
 * Phase 2B-3 (O6): 1 FAILED when an expiry hit AUDIT_UNAVAILABLE or AUDIT_REQUIRED (that hold rolled back,
 * the run stopped). Any other per-hold error keeps today's log-and-continue.
 */
class ExpireHoldsCommand extends Command
{
    use ReportsCheckOutcome;

    protected $signature = 'fintech:expire-holds
                            {--dry-run : Report expired candidates without making changes}
                            {--allow-skip : Exit 0 instead of 3 when skipped because holds are disabled (the scheduler uses it)}';

    protected $description = 'Expire wallet holds whose expiry date has passed (FE-M04).';

    public function __construct(private readonly HoldService $holdService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! config('fintech.wallet.holds_enabled', false)) {
            return $this->skipped('fintech:expire-holds: holds are disabled (fintech.wallet.holds_enabled = false); no hold was examined or expired.');
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info('[dry-run] fintech:expire-holds — no changes will be made.');
        }

        $count = 0;
        $auditFailure = null;

        WalletHold::expired()
            ->chunkById(100, function ($holds) use ($dryRun, &$count, &$auditFailure) {
                foreach ($holds as $hold) {
                    if ($dryRun) {
                        $this->line(sprintf(
                            '[dry-run] Would expire hold #%d  wallet=%d  asset=%d  amount=%s  state=%s  expires_at=%s',
                            $hold->id,
                            $hold->wallet_id,
                            $hold->asset_id,
                            $hold->amount,
                            $hold->state,
                            $hold->expires_at,
                        ));
                        $count++;
                        continue;
                    }

                    try {
                        $correlationId = (string) Str::uuid();
                        $this->holdService->expire($hold, $correlationId);

                        Log::info('fintech:expire-holds: expired hold.', [
                            'hold_id'        => $hold->id,
                            'wallet_id'      => $hold->wallet_id,
                            'asset_id'       => $hold->asset_id,
                            'amount'         => $hold->amount,
                            'correlation_id' => $correlationId,
                        ]);

                        $count++;
                    } catch (AuditUnavailableException|AuditRequiredException $e) {
                        // Phase 2B-3 (O6, fail-closed): this hold's expiry rolled back. Stop: nothing more is
                        // attempted against a broken or missing audit trail, and the command reports FAILED.
                        $auditFailure = $e::CODE;
                        $this->error($auditFailure.": hold #{$hold->id} was not expired and the run stopped ({$e->getMessage()})");

                        return false;
                    } catch (\Throwable $e) {
                        Log::error('fintech:expire-holds: failed to expire hold.', [
                            'hold_id' => $hold->id,
                            'error'   => $e->getMessage(),
                        ]);

                        $this->error("Failed to expire hold #{$hold->id}: {$e->getMessage()}");
                    }
                }
            });

        $verb = $dryRun ? 'Found' : 'Expired';
        $this->info("{$verb} {$count} holds.");

        if ($auditFailure !== null) {
            return $this->failed("{$auditFailure}: expired {$count} hold(s) before the audit failure; the remaining holds were not attempted.");
        }

        return 0;
    }
}
