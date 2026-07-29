<?php

namespace App\Jobs;

use App\Models\Wallet;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReconcileWalletBalances implements ShouldQueue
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
        Wallet::chunk(100, function ($wallets) {
            foreach ($wallets as $wallet) {
                // Compute sum of transactions amount
                $calculated = (string) $wallet->transactions()->sum('amount');
                $actual = (string) $wallet->balance;

                // Compare values with math precision (scale 8)
                if (bccomp($actual, $calculated, 8) !== 0) {
                    Log::critical("LedgerDriftAlert: Wallet ID {$wallet->id} (User ID: {$wallet->user_id}, Currency ID: {$wallet->currency_id}) has a cache discrepancy. Current balance: {$actual}, Ledger sum: {$calculated}.");
                }
            }
        });

        Log::info("ReconcileWalletBalances: Wallet integrity scan completed.");
    }
}
