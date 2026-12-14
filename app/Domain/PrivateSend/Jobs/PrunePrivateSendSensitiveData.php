<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Retention hook. Retention is an open compliance decision, so config('private_send.retention.sensitive_days') is
 * null and this job does nothing. If someone sets a value before the purge is built, it logs a warning and still
 * deletes nothing: destroying recipient data on an unreviewed rule is worse than keeping it.
 */
class PrunePrivateSendSensitiveData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        if (config('private_send.retention.sensitive_days') === null) {
            return;
        }
        Log::warning('private_send.retention.configured_but_purge_not_implemented');
    }
}
