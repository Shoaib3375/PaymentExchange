<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Marks active quotes past their expiry as expired. Create also checks the clock, so this is housekeeping. */
class ExpirePrivateSendQuotes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): int
    {
        return DB::table('private_send_quotes')
            ->where('status', 'active')->where('expires_at', '<', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }
}
