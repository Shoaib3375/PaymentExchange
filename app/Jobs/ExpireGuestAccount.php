<?php

namespace App\Jobs;

use App\Models\GuestExchange;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ExpireGuestAccount implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct() {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $expiredExchanges = GuestExchange::where('status', 'pending_payment')
            ->where('password_reset_deadline', '<', now())
            ->whereNull('account_activated_at')
            ->whereNotNull('converted_user_id')
            ->get();

        foreach ($expiredExchanges as $guestExchange) {
            $guestExchange->update(['status' => 'expired']);

            $user = $guestExchange->convertedUser;
            if ($user && $user->status === 'pending_activation') {
                $user->update(['status' => 'suspended']);
                Log::info("ExpireGuestAccount: Suspended pending user account ID {$user->id} associated with expired guest exchange {$guestExchange->reference}.");
            }
        }
    }
}
