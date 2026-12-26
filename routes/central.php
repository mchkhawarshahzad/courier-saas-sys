<?php

use App\Core\Health\HealthController;
use App\Modules\Onboarding\Http\SignupController;
use Illuminate\Support\Facades\Route;

/* Product site on the central domain. */

Route::get('/', [SignupController::class, 'home'])->name('home');
Route::get('/signup', [SignupController::class, 'create'])->name('signup');
Route::post('/signup', [SignupController::class, 'store'])->middleware('throttle:signup')->name('signup.store');
Route::get('/signup/done', [SignupController::class, 'done'])->name('signup.done');
Route::get('/signup/address', [SignupController::class, 'availability'])->middleware('throttle:60,1')->name('signup.availability');
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');
