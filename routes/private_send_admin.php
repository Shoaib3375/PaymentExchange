<?php

use App\Http\Controllers\Admin\PrivateSend\AdminTransferController;
use Illuminate\Support\Facades\Route;

/*
| Read-only operator endpoints. Loaded by PrivateSendServiceProvider only when the flag is on, under
| api/v1/admin/private-send with auth:sanctum, admin, can:view-private-send and throttle:admin.
*/

Route::get('transfers', [AdminTransferController::class, 'index'])->name('private-send.admin.transfers');
Route::get('transfers/{uuid}', [AdminTransferController::class, 'show'])->whereUuid('uuid')->name('private-send.admin.transfer');
Route::get('reconciliation', [AdminTransferController::class, 'reconciliation'])->name('private-send.admin.reconciliation');
