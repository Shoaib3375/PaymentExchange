<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\SyncExchangeRates;
use App\Jobs\ExpireGuestAccount;
use App\Jobs\ExpireQuotes;
use App\Jobs\ReconcileWalletBalances;
use App\Jobs\SyncChangeNowCurrencies;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SyncExchangeRates)->everyFiveMinutes();
Schedule::job(new ExpireGuestAccount)->hourly();
Schedule::job(new ExpireQuotes)->everyMinute();
Schedule::job(new ReconcileWalletBalances)->dailyAt('00:00');

// Sync ChangeNOW currency catalogue every 6 hours
Schedule::job(new SyncChangeNowCurrencies)->everySixHours();
