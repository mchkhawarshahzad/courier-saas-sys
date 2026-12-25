<?php

use App\Modules\Identity\Http\PasswordController;
use App\Modules\Identity\Http\ProfileController;
use App\Modules\Identity\Http\SignInController;
use App\Modules\Platform\Http\AdminController;
use App\Modules\Platform\Http\AnnouncementController;
use App\Modules\Platform\Http\DashboardController;
use App\Modules\Platform\Http\EnsureAdminActive;
use App\Modules\Platform\Http\PlanController;
use App\Modules\Platform\Http\SettingsController;
use App\Modules\Platform\Http\SupportRequestController;
use App\Modules\Platform\Http\TenantController;
use App\Modules\Platform\Http\TenantSubscriptionController;
use Illuminate\Support\Facades\Route;

/* Super admin panel on admin.{central}. */

Route::middleware('guest:platform')->group(function () {
    Route::get('/login', [SignInController::class, 'create'])->name('login');
    Route::post('/login', [SignInController::class, 'store'])->middleware('throttle:signin');
    Route::get('/forgot-password', [PasswordController::class, 'forgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordController::class, 'email'])->middleware('throttle:signin')->name('password.email');
});
Route::get('/set-password/{token}', [PasswordController::class, 'edit'])->name('password.edit');
Route::post('/set-password/{token}', [PasswordController::class, 'update'])->middleware('throttle:signin')->name('password.update');

Route::middleware(['auth:platform', 'auth.session', EnsureAdminActive::class])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('/logout', [SignInController::class, 'destroy'])->name('logout');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'password'])->name('profile.password');
    Route::get('/search', [SettingsController::class, 'search'])->name('search');

    Route::get('/companies', [TenantController::class, 'index'])->name('tenants.index');
    Route::get('/companies/new', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('/companies', [TenantController::class, 'store'])->name('tenants.store');
    Route::get('/companies/{tenant}', [TenantController::class, 'show'])->name('tenants.show');
    Route::post('/companies/{tenant}/status', [TenantController::class, 'status'])->name('tenants.status');
    Route::post('/companies/{tenant}/limits', [TenantController::class, 'override'])->name('tenants.override');
    Route::post('/companies/{tenant}/subscription', TenantSubscriptionController::class)->name('tenants.subscription');
    Route::post('/companies/{tenant}/support-access', [SupportRequestController::class, 'store'])->name('support.request');

    Route::get('/support-access', [SupportRequestController::class, 'index'])->name('support.index');
    Route::post('/support-access/{grant}/enter', [SupportRequestController::class, 'enter'])->name('support.enter');
    Route::post('/support-access/{grant}/end', [SupportRequestController::class, 'end'])->name('support.end');

    Route::resource('plans', PlanController::class)->except('show');
    Route::resource('announcements', AnnouncementController::class)->except('show');

    Route::get('/admins', [AdminController::class, 'index'])->name('admins.index');
    Route::post('/admins', [AdminController::class, 'store'])->name('admins.store');
    Route::put('/admins/{admin}', [AdminController::class, 'update'])->name('admins.update');

    Route::get('/audit', [SettingsController::class, 'audit'])->name('audit');
    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
});
