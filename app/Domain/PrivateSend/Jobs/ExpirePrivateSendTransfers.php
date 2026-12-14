<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendStateMachine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AGIO-local clocks (proposal 4.3): awaiting_deposit becomes expired at deposit_deadline_at, and an expired transfer
 * becomes abandoned after abandon_after_days. An expired transfer is still polled slowly, so a late deposit is seen.
 */
class ExpirePrivateSendTransfers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct()
    {
        $this->onQueue('low');
    }

    /** @return array{expired: int, abandoned: int} */
    public function handle(PrivateSendStateMachine $machine): array
    {
        $expired = 0;
        $abandoned = 0;

        $due = PrivateSendTransfer::query()
            ->where('state', TransferState::AwaitingDeposit->value)->where('deposit_deadline_at', '<', now())
            ->orderBy('id')->limit(200)->get();
        foreach ($due as $transfer) {
            try {
                $machine->apply($transfer, TransferState::Expired, 'system', ['next_sync_at' => now()->addMinutes(30)], reasonCode: 'deposit_window_elapsed');
                $expired++;
            } catch (Throwable $e) {
                Log::error('private_send.expire.failed', ['transfer' => $transfer->uuid, 'error_class' => $e::class]);
            }
        }

        $old = PrivateSendTransfer::query()
            ->where('state', TransferState::Expired->value)
            ->where('state_changed_at', '<', now()->subDays((int) config('private_send.transfer.abandon_after_days', 30)))
            ->orderBy('id')->limit(200)->get();
        foreach ($old as $transfer) {
            try {
                $machine->apply($transfer, TransferState::Abandoned, 'system', ['next_sync_at' => null], reasonCode: 'abandon_after_days');
                $abandoned++;
            } catch (Throwable $e) {
                Log::error('private_send.abandon.failed', ['transfer' => $transfer->uuid, 'error_class' => $e::class]);
            }
        }

        return ['expired' => $expired, 'abandoned' => $abandoned];
    }
}
