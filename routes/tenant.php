<?php

use App\Modules\Branches\Http\BranchController;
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
use App\Modules\Merchants\Http\MerchantController;
use App\Modules\Reports\Http\ReportController;
use App\Modules\Shipments\Http\BookingController;
use App\Modules\Shipments\Http\ImportController;
use App\Modules\Shipments\Http\OperationsController;
use App\Modules\Shipments\Http\ShipmentController;
use App\Modules\Shipments\Http\TrackingController;
use Illuminate\Support\Facades\Route;

/* A courier company's own host. The public website joins here in Phase 3. */

Route::middleware(EnsureCompanyOpen::class)->group(function () {
    Route::redirect('/', '/app')->name('home');
    Route::get('/brand/logo', [CompanyRecordsController::class, 'logo'])->name('logo');
    Route::get('/track', TrackingController::class)->middleware('throttle:tracking')->name('track');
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

            Route::controller(BookingController::class)->middleware('can:shipments.create')->group(function () {
                Route::get('/shipments/new', 'create')->name('shipments.create');
                Route::get('/counter', 'counter')->name('shipments.counter');
                Route::post('/shipments/quote', 'quote')->name('shipments.quote');
                Route::post('/shipments', 'store')->name('shipments.store');
            });
            Route::controller(ShipmentController::class)->prefix('shipments')->name('shipments.')->middleware('can:shipments.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/filters', 'saveFilter')->name('filters.store');
                Route::delete('/filters/{filter}', 'deleteFilter')->name('filters.destroy');
                // Each status checks its own permission as well.
                Route::get('/update-many', 'many')->name('many');
                Route::post('/update-many', 'updateMany')->name('many.update');
                Route::get('/print/{document}', 'print')->whereIn('document', ['labels', 'airway-bills'])->name('print');
                Route::get('/{shipment}', 'show')->name('show');
                Route::get('/{shipment}/edit', 'edit')->middleware('can:shipments.update')->name('edit');
                Route::put('/{shipment}', 'update')->middleware('can:shipments.update')->name('update');
                Route::post('/{shipment}/status', 'status')->name('status');
                Route::post('/{shipment}/correct', 'correct')->middleware('can:shipments.correct')->name('correct');
                Route::post('/{shipment}/files', 'attach')->middleware('can:shipments.update')->name('files.store');
                Route::get('/{shipment}/files/{attachment}', 'attachment')->name('files.show');
                Route::delete('/{shipment}/files/{attachment}', 'detach')->middleware('can:shipments.update')->name('files.destroy');
            });
            Route::controller(ImportController::class)->prefix('imports')->name('imports.')->middleware('can:shipments.import')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('/template', 'template')->name('template');
                Route::get('/{import}', 'show')->name('show');
                Route::post('/{import}/confirm', 'confirm')->name('confirm');
                Route::post('/{import}/discard', 'discard')->name('discard');
                Route::get('/{import}/errors', 'errors')->name('errors');
            });
            Route::controller(BranchController::class)->prefix('branches')->name('branches.')->group(function () {
                Route::get('/', 'index')->middleware('can:branches.view')->name('index');
                Route::get('/new', 'create')->middleware('can:branches.manage')->name('create');
                Route::post('/', 'store')->middleware('can:branches.manage')->name('store');
                Route::get('/{branch}', 'show')->middleware('can:branches.view')->name('show');
                Route::get('/{branch}/edit', 'edit')->middleware('can:branches.manage')->name('edit');
                Route::put('/{branch}', 'update')->middleware('can:branches.manage')->name('update');
                Route::put('/{branch}/active', 'active')->middleware('can:branches.manage')->name('active');
            });
            Route::controller(MerchantController::class)->prefix('merchants')->name('merchants.')->group(function () {
                Route::get('/', 'index')->middleware('can:merchants.view')->name('index');
                Route::get('/new', 'create')->middleware('can:merchants.manage')->name('create');
                Route::post('/', 'store')->middleware('can:merchants.manage')->name('store');
                Route::get('/{merchant}', 'show')->middleware('can:merchants.view')->name('show');
                Route::get('/{merchant}/edit', 'edit')->middleware('can:merchants.manage')->name('edit');
                Route::put('/{merchant}', 'update')->middleware('can:merchants.manage')->name('update');
                Route::put('/{merchant}/status', 'decide')->middleware('can:merchants.approve')->name('decide');
            });
            Route::controller(OperationsController::class)->prefix('operations')->name('operations.')->group(function () {
                Route::middleware('can:operations.manage')->group(function () {
                    Route::get('/services/new', 'service')->name('service.create');
                    Route::post('/services', 'storeService')->name('service.store');
                    Route::put('/services/{service}', 'updateService')->name('service.update');
                    Route::put('/services/{service}/rates/{scope}', 'rates')->whereIn('scope', ['domestic', 'international'])->name('rates.update');
                    Route::post('/categories', 'storeCategory')->name('categories.store');
                    Route::put('/categories/{category}', 'updateCategory')->name('categories.update');
                    Route::put('/charges', 'updateCharges')->name('charges.update');
                    Route::put('/numbers', 'updateNumbers')->name('numbers.update');
                    Route::get('/statuses/new', 'status')->name('status.create');
                    Route::post('/statuses', 'storeStatus')->name('status.store');
                    Route::put('/statuses/{status}', 'updateStatus')->name('status.update');
                    Route::delete('/statuses/{status}', 'destroyStatus')->name('status.destroy');
                });
                Route::middleware('can:operations.view')->group(function () {
                    Route::get('/services', 'services')->name('services');
                    Route::get('/services/{service}', 'service')->name('service');
                    Route::get('/charges', 'charges')->name('charges');
                    Route::get('/numbers', 'numbers')->name('numbers');
                    Route::get('/statuses', 'statuses')->name('statuses');
                    Route::get('/statuses/{status}', 'status')->name('status');
                });
            });
            Route::controller(ReportController::class)->prefix('reports')->name('reports.')->middleware('can:reports.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/exports/{export}', 'download')->middleware('can:reports.export')->name('download');
                Route::get('/{report}', 'show')->name('show');
                Route::post('/{report}/export', 'export')->middleware('can:reports.export')->name('export');
            });

            Route::get('/subscription', [CompanyRecordsController::class, 'subscription'])->name('subscription');
            Route::get('/audit', [CompanyRecordsController::class, 'audit'])->middleware('can:audit.view')->name('audit');
            Route::get('/support-access', [CompanyRecordsController::class, 'supportAccess'])->middleware('can:support_access.view')->name('support-access');
            Route::post('/support-access/{grant}', [CompanyRecordsController::class, 'decideSupport'])->middleware('can:support_access.manage')->name('support-access.decide');
        });
    });
});
