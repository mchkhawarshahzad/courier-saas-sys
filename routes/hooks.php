<?php

use App\Modules\Messaging\Http\HookController;
use App\Modules\Shops\Http\ShopHookController;
use Illuminate\Support\Facades\Route;

/* Calls from providers to a company's host: no session, no form token. Each proves itself with a signature. */

Route::post('/hooks/shops/{shop}', ShopHookController::class)->middleware('throttle:600,1')->name('shop');

Route::controller(HookController::class)->middleware('throttle:600,1')->group(function () {
    Route::post('/hooks/twilio/{message}', 'twilio')->name('twilio');
    Route::get('/hooks/whatsapp', 'verifyWhatsApp')->name('whatsapp.verify');
    Route::post('/hooks/whatsapp', 'whatsApp')->name('whatsapp');
    // The one-click button of mail programs (RFC 8058) sends no token either; the address is the proof.
    Route::post('/messages/{message}/stop', 'stop')->name('stop');
});
