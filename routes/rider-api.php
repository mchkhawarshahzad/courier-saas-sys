<?php

/*
 * The API of the rider app, on every company's own address: https://{company}/api/rider/v1.
 * What the app of today relies on is not changed here; a change that breaks it gets /v2.
 */

use App\Modules\RiderApp\Http\RiderApiController;
use App\Modules\RiderApp\Http\RiderDeviceAuth;
use App\Modules\RiderApp\Http\RiderSessionController;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

Route::get('/company', [RiderSessionController::class, 'company'])->middleware('throttle:tracking')->name('company');
Route::post('/session', [RiderSessionController::class, 'store'])->middleware('throttle:signin')->name('session.store');

Route::middleware([RiderDeviceAuth::class, 'throttle:rider-api', SubstituteBindings::class])->group(function () {
    Route::controller(RiderSessionController::class)->group(function () {
        Route::put('/session', 'update')->name('session.update');
        Route::delete('/session', 'destroy')->name('session.destroy');
    });
    Route::controller(RiderApiController::class)->group(function () {
        Route::get('/work', 'work')->name('work');
        Route::post('/uploads', 'upload')->name('uploads');
        Route::post('/actions', 'actions')->name('actions');
        Route::post('/positions', 'positions')->name('positions');
        Route::post('/stops/{stop}/code', 'code')->name('stops.code');
        Route::get('/history', 'history')->name('history');
        Route::get('/history/{attempt}/{kind}', 'proof')->whereNumber('attempt')->whereIn('kind', ['signature', 'photo'])->name('history.proof');
        Route::post('/cash', 'handIn')->name('cash.hand-in');
    });
});
