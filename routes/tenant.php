<?php

use App\Modules\Company\Http\CompanyRecordsController;
use App\Modules\Company\Http\DashboardController;
use App\Modules\Company\Http\EnsureCompanyOpen;
use App\Modules\Company\Http\EnsureStaffAccess;
use App\Modules\Company\Http\SearchController;
use App\Modules\Company\Http\SettingsController;
use App\Modules\Company\Http\SupportEntryController;
use App\Modules\Identity\Http\PasswordController;
use App\Modules\Identity\Http\ProfileController;
use App\Modules\Identity\Http\RoleController;
use App\Modules\Identity\Http\SignInController;
use App\Modules\Identity\Http\StaffController;
use Illuminate\Support\Facades\Route;

/* A courier company's own host. The public website joins here in Phase 3. */

Route::middleware(EnsureCompanyOpen::class)->group(function () {
    Route::redirect('/', '/app')->name('home');
    Route::get('/brand/logo', [CompanyRecordsController::class, 'logo'])->name('logo');
    Route::get('/support/enter/{token}', SupportEntryController::class)->middleware('throttle:signin')->name('support.enter');

    Route::prefix('app')->group(function () {
        Route::middleware('guest:web')->group(function () {
            Route::get('/login', [SignInController::class, 'create'])->name('login');
            Route::post('/login', [SignInController::class, 'store'])->middleware('throttle:signin');
            Route::get('/forgot-password', [PasswordController::class, 'forgot'])->name('password.request');
            Route::post('/forgot-password', [PasswordController::class, 'email'])->middleware('throttle:signin')->name('password.email');
        });
        Route::get('/set-password/{token}', [PasswordController::class, 'edit'])->name('password.edit');
        Route::post('/set-password/{token}', [PasswordController::class, 'update'])->middleware('throttle:signin')->name('password.update');

        Route::middleware(['auth:web', 'auth.session', EnsureStaffAccess::class])->group(function () {
            Route::get('/', [DashboardController::class, 'show'])->name('dashboard');
            Route::post('/logout', [SignInController::class, 'destroy'])->name('logout');
            Route::get('/search', SearchController::class)->name('search');
            Route::post('/announcements/{announcement}/dismiss', [DashboardController::class, 'dismissAnnouncement'])->name('announcements.dismiss');

            Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
            Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::put('/profile/password', [ProfileController::class, 'password'])->name('profile.password');

            Route::middleware('can:settings.update')->group(function () {
                Route::post('/setup/later', [DashboardController::class, 'deferSetup'])->name('setup.later');
                Route::get('/setup/{step?}', [SettingsController::class, 'setup'])->whereIn('step', ['profile', 'regional', 'branding', 'team'])->name('setup');
                Route::post('/setup/{step}', [SettingsController::class, 'completeStep'])->whereIn('step', ['profile', 'regional', 'branding', 'team'])->name('setup.store');
                Route::put('/settings/{section}', [SettingsController::class, 'update'])->whereIn('section', ['profile', 'regional', 'branding'])->name('settings.update');
            });
            Route::get('/settings/{section?}', [SettingsController::class, 'edit'])->whereIn('section', ['profile', 'regional', 'branding'])->middleware('can:settings.view')->name('settings');

            Route::get('/staff', [StaffController::class, 'index'])->middleware('can:users.view')->name('staff.index');
            Route::get('/staff/new', [StaffController::class, 'create'])->middleware('can:users.create')->name('staff.create');
            Route::post('/staff', [StaffController::class, 'store'])->middleware('can:users.create')->name('staff.store');
            Route::get('/staff/{user}', [StaffController::class, 'edit'])->middleware('can:users.view')->name('staff.edit');
            Route::put('/staff/{user}', [StaffController::class, 'update'])->middleware('can:users.update')->name('staff.update');
            Route::put('/staff/{user}/active', [StaffController::class, 'active'])->middleware('can:users.deactivate')->name('staff.active');
            Route::post('/staff/{user}/invite', [StaffController::class, 'invite'])->middleware('can:users.create')->name('staff.invite');

            Route::get('/roles', [RoleController::class, 'index'])->middleware('can:roles.view')->name('roles.index');
            Route::get('/roles/new', [RoleController::class, 'create'])->middleware('can:roles.manage')->name('roles.create');
            Route::post('/roles', [RoleController::class, 'store'])->middleware('can:roles.manage')->name('roles.store');
            Route::get('/roles/{role}', [RoleController::class, 'edit'])->middleware('can:roles.view')->name('roles.edit');
            Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('can:roles.manage')->name('roles.update');
            Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('can:roles.manage')->name('roles.destroy');

            Route::get('/subscription', [CompanyRecordsController::class, 'subscription'])->name('subscription');
            Route::get('/audit', [CompanyRecordsController::class, 'audit'])->middleware('can:audit.view')->name('audit');
            Route::get('/support-access', [CompanyRecordsController::class, 'supportAccess'])->middleware('can:support_access.view')->name('support-access');
            Route::post('/support-access/{grant}', [CompanyRecordsController::class, 'decideSupport'])->middleware('can:support_access.manage')->name('support-access.decide');
        });
    });
});
