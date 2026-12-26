<?php

use App\Modules\Identity\Http\PasswordController;
use App\Modules\Identity\Http\ProfileController;
use App\Modules\Identity\Http\SignInController;
use App\Modules\Identity\Http\TwoFactorController;
use App\Modules\Operations\Http\SystemController;
use App\Modules\Platform\Http\AddonController;
use App\Modules\Platform\Http\AdminController;
use App\Modules\Platform\Http\AnnouncementController;
use App\Modules\Platform\Http\CouponController;
use App\Modules\Platform\Http\DashboardController;
use App\Modules\Platform\Http\EnsureAdminActive;
use App\Modules\Platform\Http\InvoiceController;
use App\Modules\Platform\Http\MoneyController;
use App\Modules\Platform\Http\PlanController;
use App\Modules\Platform\Http\PlatformTicketController;
use App\Modules\Platform\Http\SettingsController;
use App\Modules\Platform\Http\SupportRequestController;
use App\Modules\Platform\Http\TenantBillingController;
use App\Modules\Platform\Http\TenantController;
use App\Modules\Platform\Http\TenantSubscriptionController;
use App\Modules\Platform\Http\UsageController;
use Illuminate\Support\Facades\Route;

/* Super admin panel on admin.{central}. */

Route::middleware('guest:platform')->group(function () {
    Route::get('/login', [SignInController::class, 'create'])->name('login');
    Route::post('/login', [SignInController::class, 'store'])->middleware('throttle:signin');
    Route::get('/forgot-password', [PasswordController::class, 'forgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordController::class, 'email'])->middleware('throttle:signin')->name('password.email');
});
Route::get('/two-factor', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
Route::post('/two-factor', [TwoFactorController::class, 'answer'])->middleware('throttle:signin')->name('two-factor.answer');
Route::get('/set-password/{token}', [PasswordController::class, 'edit'])->name('password.edit');
Route::post('/set-password/{token}', [PasswordController::class, 'update'])->middleware('throttle:signin')->name('password.update');

Route::middleware(['auth:platform', 'auth.session', EnsureAdminActive::class])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('/logout', [SignInController::class, 'destroy'])->name('logout');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'password'])->name('profile.password');
    Route::controller(TwoFactorController::class)->prefix('profile/two-factor')->group(function () {
        Route::get('/', 'show')->name('two-factor');
        Route::post('/', 'begin')->middleware('throttle:signin')->name('two-factor.begin');
        Route::post('/confirm', 'confirm')->middleware('throttle:signin')->name('two-factor.confirm');
        Route::post('/codes', 'codes')->middleware('throttle:signin')->name('two-factor.codes');
        Route::post('/off', 'off')->middleware('throttle:signin')->name('two-factor.off');
    });
    Route::get('/search', [SettingsController::class, 'search'])->name('search');

    Route::get('/companies', [TenantController::class, 'index'])->name('tenants.index');
    Route::get('/companies/new', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('/companies', [TenantController::class, 'store'])->name('tenants.store');
    Route::get('/companies/{tenant}', [TenantController::class, 'show'])->name('tenants.show');
    Route::delete('/companies/{tenant}/data', [TenantController::class, 'purge'])->name('tenants.purge');
    Route::post('/companies/{tenant}/status', [TenantController::class, 'status'])->name('tenants.status');
    Route::post('/companies/{tenant}/limits', [TenantController::class, 'override'])->name('tenants.override');
    Route::post('/companies/{tenant}/subscription', TenantSubscriptionController::class)->name('tenants.subscription');
    Route::post('/companies/{tenant}/support-access', [SupportRequestController::class, 'store'])->name('support.request');

    Route::get('/support-access', [SupportRequestController::class, 'index'])->name('support.index');
    Route::post('/support-access/{grant}/enter', [SupportRequestController::class, 'enter'])->name('support.enter');
    Route::post('/support-access/{grant}/end', [SupportRequestController::class, 'end'])->name('support.end');

    Route::resource('plans', PlanController::class)->except('show');
    Route::controller(InvoiceController::class)->group(function () {
        Route::get('/invoices', 'index')->name('invoices.index');
        Route::get('/invoices/{invoice}', 'show')->name('invoices.show');
        Route::get('/invoices/{invoice}/pdf', 'pdf')->name('invoices.pdf');
        Route::post('/invoices/{invoice}/payments', 'pay')->name('invoices.pay');
        Route::post('/invoices/{invoice}/withdraw', 'void')->name('invoices.void');
        Route::post('/invoices/{invoice}/refunds', 'refund')->name('invoices.refund');
        Route::post('/refunds/{refund}/ask', 'refundAgain')->name('refunds.ask');
        Route::post('/companies/{tenant}/invoices', 'store')->name('tenants.invoice');
    });
    Route::controller(TenantBillingController::class)->prefix('companies/{tenant}')->name('tenants.')->group(function () {
        Route::post('/add-ons/give', 'giveAddon')->name('addons.give');
        Route::post('/add-ons/sell', 'sellAddon')->name('addons.sell');
        Route::post('/shipment-credits', 'shipmentCredits')->name('shipment-credits');
        Route::post('/credit', 'credit')->name('credit');
        Route::post('/coupon', 'coupon')->name('coupon');
        Route::post('/tax', 'tax')->name('tax');
    });
    Route::post('/company-add-ons/{held}/end', [TenantBillingController::class, 'endAddon'])->name('tenant-addons.end');
    Route::resource('addons', AddonController::class)->except('show');
    Route::post('/addons/{addon}/costs', [AddonController::class, 'cost'])->name('addons.cost');
    Route::resource('coupons', CouponController::class)->except(['show', 'destroy']);
    Route::controller(MoneyController::class)->prefix('money')->name('money.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/costs', 'costs')->name('costs');
        Route::post('/costs', 'addCost')->name('costs.store');
        Route::post('/costs/{cost}/reverse', 'reverseCost')->name('costs.reverse');
    });
    Route::controller(SystemController::class)->prefix('system')->group(function () {
        Route::get('/', 'show')->name('system');
        Route::post('/backup', 'backup')->name('system.backup');
        Route::get('/faults', 'faults')->name('system.faults');
        Route::put('/faults/{issue}', 'solve')->name('system.faults.solve');
        Route::get('/speed', 'speed')->name('system.speed');
        Route::get('/jobs', 'jobs')->name('system.jobs');
        Route::post('/jobs/{job}', 'job')->name('system.jobs.update');
    });
    Route::get('/usage', UsageController::class)->name('usage');
    Route::controller(PlatformTicketController::class)->prefix('tickets')->name('tickets.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{ticket}', 'show')->name('show');
        Route::post('/{ticket}', 'answer')->name('answer');
        Route::put('/{ticket}', 'update')->name('update');
        Route::get('/{ticket}/files/{message}', 'file')->name('file');
    });
    Route::resource('announcements', AnnouncementController::class)->except('show');

    Route::get('/admins', [AdminController::class, 'index'])->name('admins.index');
    Route::post('/admins', [AdminController::class, 'store'])->name('admins.store');
    Route::put('/admins/{admin}', [AdminController::class, 'update'])->name('admins.update');

    Route::get('/audit', [SettingsController::class, 'audit'])->name('audit');
    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::put('/settings/billing', [SettingsController::class, 'billing'])->name('settings.billing');
    Route::put('/settings/security', [SettingsController::class, 'security'])->name('settings.security');
    Route::put('/settings/stripe', [SettingsController::class, 'stripe'])->name('settings.stripe');
    Route::delete('/settings/stripe', [SettingsController::class, 'stripeOff'])->name('settings.stripe.off');
});
