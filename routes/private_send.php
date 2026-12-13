<?php

use App\Http\Controllers\Api\PrivateSend\AssetController;
use App\Http\Controllers\Api\PrivateSend\QuoteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AGIO Private Send routes
|--------------------------------------------------------------------------
| Loaded by PrivateSendServiceProvider only when AGIO_PRIVATE_SEND_ENABLED is true. With the flag off none of these
| exist (plain 404). The prefix and the common middleware are applied by the provider.
*/

Route::get('assets', [AssetController::class, 'index'])
    ->middleware('throttle:private-send-assets')
    ->name('private-send.assets');

Route::post('quote', [QuoteController::class, 'store'])
    ->middleware(['private-send.create', 'private-send.jurisdiction', 'throttle:private-send-quote'])
    ->name('private-send.quote');
