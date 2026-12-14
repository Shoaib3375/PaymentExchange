<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use App\Domain\PrivateSend\Enums\TransferState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Every minute: lease a batch of due transfers (FOR UPDATE SKIP LOCKED, so two pollers never take the same row)
 * and dispatch one SyncPrivateSendTransfer per row.
 */
class PollPrivateSendTransfers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct()
    {
        $this->onQueue('default');
    }

    /** @return list<int> ids dispatched */
    public function handle(): array
    {
        $pollable = array_map(fn (TransferState $s) => $s->value, array_filter(TransferState::cases(), fn (TransferState $s) => $s->isPollable()));
        $batch = max(1, (int) config('private_send.polling.batch_size', 50));
        $lease = max(10, (int) config('private_send.polling.lease_seconds', 60));
        $marks = implode(',', array_fill(0, count($pollable), '?'));

        $ids = DB::transaction(function () use ($pollable, $batch, $lease, $marks): array {
            $rows = DB::select(
                "SELECT id FROM private_send_transfers
                 WHERE next_sync_at <= now() AND state IN ({$marks})
                   AND (sync_locked_until IS NULL OR sync_locked_until < now())
                 ORDER BY next_sync_at
                 LIMIT ? FOR UPDATE SKIP LOCKED",
                [...$pollable, $batch]
            );
            $ids = array_map(fn ($r) => (int) $r->id, $rows);
            if ($ids !== []) {
                DB::table('private_send_transfers')->whereIn('id', $ids)->update(['sync_locked_until' => now()->addSeconds($lease)]);
            }

            return $ids;
        });

        foreach ($ids as $id) {
            SyncPrivateSendTransfer::dispatch($id);
        }

        return $ids;
    }
}
