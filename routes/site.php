<?php

use App\Modules\Shipments\Http\TrackingController;
use App\Modules\Website\Http\ContactController;
use App\Modules\Website\Http\PageController;
use App\Modules\Website\Http\QuoteController;
use App\Modules\Website\Http\RegistrationController;
use App\Modules\Website\Http\WebBookingController;
use Illuminate\Support\Facades\Route;

/* The public website. Loaded once for the main language and once under /{locale}. Addresses match PageKinds. */

Route::get('/', [PageController::class, 'home'])->name('home');
Route::get('/track', TrackingController::class)->middleware('throttle:tracking')->name('track');
Route::get('/rates', QuoteController::class)->middleware('throttle:quote')->name('rates');
Route::get('/branches', [PageController::class, 'branches'])->name('branches');
Route::get('/contact', [ContactController::class, 'create'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:public-form');

Route::controller(WebBookingController::class)->prefix('book')->group(function () {
    Route::get('/', 'create')->name('book');
    Route::post('/', 'store')->middleware('throttle:public-form')->name('book.store');
    Route::post('/quote', 'quote')->middleware('throttle:quote')->name('book.quote');
    Route::get('/done', 'booked')->middleware('signed')->name('booked');
    Route::get('/label', 'label')->middleware('signed:paper')->name('label');
});

Route::get('/merchants', [RegistrationController::class, 'merchantForm'])->name('merchants');
Route::post('/merchants', [RegistrationController::class, 'merchant'])->middleware('throttle:public-form');
Route::get('/customer-login', [PageController::class, 'signIn'])->defaults('area', 'customer')->name('customer-login');
Route::post('/customer-login', [RegistrationController::class, 'customer'])->middleware('throttle:public-form')->name('register');
Route::get('/merchant-login', [PageController::class, 'signIn'])->defaults('area', 'merchant')->name('merchant-login');
