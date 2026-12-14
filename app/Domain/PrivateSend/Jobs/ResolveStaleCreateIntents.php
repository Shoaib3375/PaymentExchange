<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendReconciliationService;
use App\Domain\PrivateSend\PrivateSendStateMachine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Watchdog for create intents (proposal 4.4).
 *  - create_requested with create_attempted_at older than the stale window and no outcome: a worker died during the
 *    POST. The provider may or may not have created the transfer, so the state is create_unknown (never a retry).
 *  - create_requested that nobody ever claimed: nothing was posted, so the create is provably not made. The
 *    watchdog claims it with the same conditional UPDATE the request path uses, so a late replay cannot race it.
 */
class ResolveStaleCreateIntents implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct()
    {
        $this->onQueue('default');
    }

    /** @return array{unknown: int, failed: int} */
    public function handle(PrivateSendStateMachine $machine, PrivateSendReconciliationService $reconciliation): array
    {
        $stale = max(10, (int) config('private_send.transfer.create_intent_stale_seconds', 60));
        $unknown = 0;
        $failed = 0;

        $attempted = PrivateSendTransfer::query()
            ->where('state', TransferState::CreateRequested->value)
            ->whereNotNull('create_attempted_at')->where('create_attempted_at', '<', now()->subSeconds($stale))
            ->orderBy('id')->limit(100)->get();
        foreach ($attempted as $transfer) {
            try {
                $updated = $machine->apply($transfer, TransferState::CreateUnknown, 'system', [], null, null, 'create_outcome_missing', ['reason' => 'no_outcome_recorded']);
                $reconciliation->open($updated, ReconciliationKind::CreateUnknown, 'critical', ['reason' => 'no_outcome_recorded']);
                $unknown++;
            } catch (Throwable $e) {
                Log::error('private_send.stale_intent.unknown_failed', ['transfer' => $transfer->uuid, 'error_class' => $e::class]);
            }
        }

        $unclaimed = PrivateSendTransfer::query()
            ->where('state', TransferState::CreateRequested->value)
            ->whereNull('create_attempted_at')->where('created_at', '<', now()->subSeconds($stale * 10))
            ->orderBy('id')->limit(100)->get();
        foreach ($unclaimed as $transfer) {
            $claimed = DB::table('private_send_transfers')
                ->where('id', $transfer->id)->whereNull('create_attempted_at')->where('state', TransferState::CreateRequested->value)
                ->update(['create_attempted_at' => now()]);
            if ($claimed !== 1) {
                continue;
            }
            try {
                $machine->apply($transfer->refresh(), TransferState::CreateFailed, 'system', [], null, null, 'intent_never_attempted', ['reason' => 'nothing_was_posted']);
                $failed++;
            } catch (Throwable $e) {
                Log::error('private_send.stale_intent.fail_failed', ['transfer' => $transfer->uuid, 'error_class' => $e::class]);
            }
        }

        return ['unknown' => $unknown, 'failed' => $failed];
    }
}
