<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendStatusSynchronizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One poll of one transfer. A single attempt: the next scheduled poll is the retry. */
class SyncPrivateSendTransfer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly int $transferId)
    {
        $this->onQueue('default');
    }

    public function handle(PrivateSendStatusSynchronizer $synchronizer): void
    {
        $transfer = PrivateSendTransfer::query()->find($this->transferId);
        if ($transfer === null) {
            return;
        }
        $synchronizer->sync($transfer);
    }

    public function failed(Throwable $e): void
    {
        Log::error('private_send.sync.job_failed', ['transfer_id' => $this->transferId, 'error_class' => $e::class]);
        // Release the lease so the transfer is polled again after a short pause, not after the full lease.
        DB::table('private_send_transfers')->where('id', $this->transferId)->update([
            'sync_locked_until' => null, 'next_sync_at' => now()->addMinutes(2),
        ]);
    }
}
