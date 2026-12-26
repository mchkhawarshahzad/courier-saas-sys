<?php

use App\Modules\Api\Http\DocsController;
use App\Modules\Api\Http\PortalApiController;
use App\Modules\Billing\Http\SubscriptionController;
use App\Modules\Branches\Http\BranchController;
use App\Modules\Carriers\Http\CarrierController;
use App\Modules\Carriers\Http\CarrierInvoiceController;
use App\Modules\Carriers\Http\HandoverController;
use App\Modules\Company\Http\CompanyRecordsController;
use App\Modules\Company\Http\DashboardController;
use App\Modules\Company\Http\EnsureCompanyOpen;
use App\Modules\Company\Http\EnsureStaffAccess;
use App\Modules\Company\Http\PlatformSupportController;
use App\Modules\Company\Http\SearchController;
use App\Modules\Company\Http\SettingsController;
use App\Modules\Company\Http\SupportEntryController;
use App\Modules\Customs\Http\BorderRulesController;
use App\Modules\Customs\Http\CustomsController;
use App\Modules\Dispatch\Http\DispatchController;
use App\Modules\Dispatch\Http\ProofController;
use App\Modules\Dispatch\Http\RunController;
use App\Modules\Finance\Http\BooksController;
use App\Modules\Finance\Http\CashController;
use App\Modules\Finance\Http\InvoiceController;
use App\Modules\Finance\Http\MerchantAccountController;
use App\Modules\Finance\Http\SettlementController;
use App\Modules\Hub\Http\HubController;
use App\Modules\Identity\Http\PasswordController;
use App\Modules\Identity\Http\ProfileController;
use App\Modules\Identity\Http\RoleController;
use App\Modules\Identity\Http\SignInController;
use App\Modules\Identity\Http\StaffController;
use App\Modules\Identity\Http\TwoFactorController;
use App\Modules\Merchants\Http\MerchantController;
use App\Modules\Merchants\Http\Portal\TeamController;
use App\Modules\Merchants\Http\RequestController;
use App\Modules\Messaging\Channels;
use App\Modules\Messaging\Http\HookController;
use App\Modules\Messaging\Http\NotificationController;
use App\Modules\Onboarding\Http\ContactImportController;
use App\Modules\Partners\Http\PartnerController;
use App\Modules\Pricing\Http\PricingController;
use App\Modules\Privacy\Http\PrivacyController;
use App\Modules\Reports\Http\ReportController;
use App\Modules\Returns\Http\ReturnController;
use App\Modules\RiderApp\Http\AppMessageController;
use App\Modules\Riders\Http\RiderController;
use App\Modules\Riders\Http\VehicleController;
use App\Modules\Shipments\Http\BookingController;
use App\Modules\Shipments\Http\ImportController;
use App\Modules\Shipments\Http\OperationsController;
use App\Modules\Shipments\Http\ShipmentController;
use App\Modules\Sla\Http\SlaController;
use App\Modules\Support\Http\ClaimController;
use App\Modules\Support\Http\CustomerTicketController;
use App\Modules\Support\Http\SupportRulesController;
use App\Modules\Support\Http\TicketController;
use App\Modules\Website\Http\Admin\DomainController;
use App\Modules\Website\Http\Admin\WebsiteListController;
use App\Modules\Website\Http\Admin\WebsiteMediaController;
use App\Modules\Website\Http\Admin\WebsitePageController;
use App\Modules\Website\Http\Admin\WebsiteSettingsController;
use App\Modules\Website\Http\PageController;
use App\Modules\Website\Http\UseLanguage;
use App\Modules\Website\SiteLists;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/* A courier company's own host: the staff panel here, the merchant portal and customer account in portal.php, the website in site.php. */

Route::middleware(EnsureCompanyOpen::class)->group(function () {
    Route::get('/brand/logo', [CompanyRecordsController::class, 'logo'])->name('logo');
    Route::get('/media/{file}', [PageController::class, 'media'])->name('media');
    Route::get('/sitemap.xml', [PageController::class, 'sitemap'])->name('sitemap');
    Route::get('/messages/{message}/stop', [HookController::class, 'stopPage'])->middleware([UseLanguage::class, 'throttle:tracking'])->name('messages.stop');
    // The key in the address is the only way in, so it is as long as a password and never listed.
    Route::controller(CustomerTicketController::class)->prefix('ticket/{ticket}/{key}')->name('ticket.')->middleware([UseLanguage::class.':person', 'throttle:tracking'])->group(function () {
        Route::get('/', 'visit')->name('show');
        Route::post('/', 'visitorWrites')->name('write');
        Route::get('/files/{file}', 'visitorFile')->name('file');
    });
    Route::controller(DocsController::class)->prefix('developers')->name('developers.')->group(function () {
        Route::get('/', 'show')->middleware(UseLanguage::class)->name('show');
        Route::get('/openapi.json', 'openapi')->name('openapi');
        Route::get('/clients/{language}', 'client')->whereIn('language', array_keys(DocsController::CLIENTS))->name('client');
    });
    Route::get('/robots.txt', [PageController::class, 'robots'])->name('robots');
    Route::get('/support/enter/{token}', SupportEntryController::class)->middleware('throttle:signin')->name('support.enter');

    Route::prefix('app')->group(function () {
        Route::middleware('guest:web')->group(function () {
            Route::get('/login', [SignInController::class, 'create'])->name('login');
            Route::post('/login', [SignInController::class, 'store'])->middleware('throttle:signin');
            Route::get('/forgot-password', [PasswordController::class, 'forgot'])->name('password.request');
            Route::post('/forgot-password', [PasswordController::class, 'email'])->middleware('throttle:signin')->name('password.email');
        });
        Route::get('/two-factor', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
        Route::post('/two-factor', [TwoFactorController::class, 'answer'])->middleware('throttle:signin')->name('two-factor.answer');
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
            Route::controller(TwoFactorController::class)->prefix('profile/two-factor')->group(function () {
                Route::get('/', 'show')->name('two-factor');
                Route::post('/', 'begin')->middleware('throttle:signin')->name('two-factor.begin');
                Route::post('/confirm', 'confirm')->middleware('throttle:signin')->name('two-factor.confirm');
                Route::post('/codes', 'codes')->middleware('throttle:signin')->name('two-factor.codes');
                Route::post('/off', 'off')->middleware('throttle:signin')->name('two-factor.off');
            });

            Route::controller(PrivacyController::class)->prefix('privacy')->middleware('can:privacy.manage')->group(function () {
                Route::get('/', 'edit')->name('privacy');
                Route::put('/security', 'security')->name('privacy.security');
                Route::put('/retention', 'retention')->name('privacy.retention');
                Route::get('/person', 'person')->name('privacy.person');
                Route::post('/person/export', 'export')->name('privacy.export');
                Route::post('/person/erase', 'erase')->name('privacy.erase');
            });
            Route::middleware('can:settings.update')->group(function () {
                Route::post('/setup/later', [DashboardController::class, 'deferSetup'])->name('setup.later');
                Route::get('/setup/{step?}', [SettingsController::class, 'setup'])->whereIn('step', ['profile', 'regional', 'branding', 'team', 'data', 'sample'])->name('setup');
                Route::post('/setup/{step}', [SettingsController::class, 'completeStep'])->whereIn('step', ['profile', 'regional', 'branding', 'team', 'data', 'sample'])->name('setup.store');
                Route::put('/settings/{section}', [SettingsController::class, 'update'])->whereIn('section', ['profile', 'regional', 'branding'])->name('settings.update');
            });
            Route::get('/settings/{section?}', [SettingsController::class, 'edit'])->whereIn('section', ['profile', 'regional', 'branding'])->middleware('can:settings.view')->name('settings');

            Route::get('/staff', [StaffController::class, 'index'])->middleware('can:users.view')->name('staff.index');
            Route::get('/staff/new', [StaffController::class, 'create'])->middleware('can:users.create')->name('staff.create');
            Route::post('/staff', [StaffController::class, 'store'])->middleware('can:users.create')->name('staff.store');
            Route::get('/staff/{user}', [StaffController::class, 'edit'])->middleware('can:users.view')->name('staff.edit');
            Route::put('/staff/{user}', [StaffController::class, 'update'])->middleware('can:users.update')->name('staff.update');
            Route::put('/staff/{user}/active', [StaffController::class, 'active'])->middleware('can:users.deactivate')->name('staff.active');
            Route::delete('/staff/{user}/two-factor', [StaffController::class, 'resetTwoFactor'])->middleware('can:users.update')->name('staff.two-factor');
            Route::post('/staff/{user}/invite', [StaffController::class, 'invite'])->middleware('can:users.create')->name('staff.invite');

            Route::controller(PartnerController::class)->prefix('partners')->name('partners.')->middleware('can:partners.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::middleware('can:partners.manage')->group(function () {
                    Route::get('/new', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{partner}/edit', 'edit')->name('edit');
                    Route::put('/{partner}', 'update')->name('update');
                    Route::get('/{partner}/agreements/new', 'agreement')->name('agreements.create');
                    Route::post('/{partner}/agreements', 'agree')->name('agreements.store');
                    Route::put('/{partner}/agreements/{agreement}/end', 'end')->name('agreements.end');
                    Route::delete('/{partner}/agreements/{agreement}', 'remove')->name('agreements.destroy');
                });
                Route::get('/{partner}/agreements/{agreement}/file', 'file')->name('agreements.file');
                Route::post('/{partner}/statements', 'prepare')->middleware('can:partners.settle')->name('statements.store');
                Route::get('/{partner}/statements/{statement}', 'statement')->name('statements.show');
                Route::get('/{partner}/statements/{statement}/pdf', 'pdf')->name('statements.pdf');
                Route::post('/{partner}/statements/{statement}/approve', 'approve')->middleware('can:settlements.approve')->name('statements.approve');
                Route::post('/{partner}/statements/{statement}/discard', 'discard')->middleware('can:partners.settle')->name('statements.discard');
                Route::post('/{partner}/statements/{statement}/pay', 'pay')->middleware('can:settlements.pay')->name('statements.pay');
                Route::get('/{partner}', 'show')->name('show');
            });
            Route::controller(CarrierController::class)->prefix('carriers')->name('carriers.')->middleware('can:carriers.view')->group(function () {
                Route::get('/accounts', 'index')->name('index');
                Route::controller(HandoverController::class)->group(function () {
                    Route::get('/', 'index')->name('parcels');
                    Route::get('/pickups', 'pickups')->middleware('can:carriers.handover')->name('pickups');
                    Route::post('/pickups', 'pickup')->middleware(['can:carriers.handover', 'throttle:20,1'])->name('pickups.store');
                });
                Route::controller(CarrierInvoiceController::class)->prefix('invoices')->name('invoices.')->middleware('can:carriers.invoices')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{invoice}', 'show')->name('show');
                    Route::get('/{invoice}/file', 'file')->name('file');
                    Route::put('/{invoice}', 'decide')->name('decide');
                    Route::post('/{invoice}/accept', 'post')->name('post');
                    Route::post('/{invoice}/discard', 'discard')->name('discard');
                });
                Route::middleware('can:carriers.manage')->group(function () {
                    Route::post('/', 'store')->name('store');
                    Route::put('/{account}', 'update')->name('update');
                    Route::post('/{account}/check', 'check')->middleware('throttle:20,1')->name('check');
                    Route::post('/{account}/active', 'active')->name('active');
                    Route::delete('/{account}', 'destroy')->name('destroy');
                });
            });
            Route::controller(NotificationController::class)->prefix('notifications')->name('notifications.')->middleware('can:notifications.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/log', 'log')->name('log');
                Route::middleware('can:notifications.manage')->group(function () {
                    Route::put('/', 'rules')->name('rules');
                    Route::post('/log/{message}', 'again')->name('again');
                    Route::get('/channels', 'channels')->name('channels');
                    Route::put('/channels/{channel}', 'saveChannel')->whereIn('channel', array_keys(Channels::SETTINGS))->name('channels.update');
                    Route::post('/channels/{channel}/test', 'test')->whereIn('channel', array_keys(Channels::SETTINGS))->middleware('throttle:10,1')->name('channels.test');
                    Route::get('/texts/{event}/{audience}/{channel}', 'text')->name('text');
                    Route::put('/texts/{event}/{audience}/{channel}', 'saveText')->name('text.update');
                    Route::delete('/texts/{event}/{audience}/{channel}', 'resetText')->name('text.reset');
                });
            });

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
            Route::controller(ProofController::class)->prefix('shipments/{shipment}')->name('shipments.')->middleware('can:shipments.view')->group(function () {
                // Recording checks the permission of the status it leads to.
                Route::get('/hand-over', 'create')->name('hand-over');
                Route::post('/hand-over', 'store')->name('hand-over.store');
                Route::post('/code', 'code')->middleware('can:shipments.deliver')->name('code');
                Route::get('/proofs/{proof}/{kind}', 'file')->whereIn('kind', ['signature', 'photo'])->name('proofs.file');
                Route::get('/proofs/{proof}', 'pdf')->name('proofs.pdf');
            });
            Route::post('/shipments/{shipment}/returns', [ReturnController::class, 'store'])->middleware(['can:shipments.view', 'can:returns.create'])->name('returns.store');
            Route::controller(ReturnController::class)->prefix('returns')->name('returns.')->middleware('can:returns.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/{return}', 'show')->name('show');
                Route::post('/{return}/decide', 'decide')->middleware('can:returns.authorise')->name('decide');
                Route::post('/{return}/hand-over', 'handOver')->middleware('can:shipments.exceptions')->name('hand-over');
            });
            Route::controller(DispatchController::class)->prefix('dispatch')->group(function () {
                Route::middleware('can:dispatch.view')->group(function () {
                    Route::get('/', 'board')->name('dispatch');
                    Route::get('/map', 'map')->name('dispatch.map');
                    Route::get('/positions', 'positions')->name('dispatch.positions');
                    Route::get('/settings', 'settings')->name('dispatch.settings');
                });
                Route::middleware('can:dispatch.manage')->group(function () {
                    Route::post('/', 'assign')->name('dispatch.assign');
                    Route::put('/settings', 'saveSettings')->middleware('can:operations.manage')->name('dispatch.settings.update');
                    Route::get('/zones/new', 'zone')->name('dispatch.zones.create');
                    Route::post('/zones', 'saveZone')->name('dispatch.zones.store');
                    Route::get('/zones/{zone}', 'zone')->name('dispatch.zones.edit');
                    Route::put('/zones/{zone}', 'saveZone')->name('dispatch.zones.update');
                });
            });
            Route::controller(RunController::class)->group(function () {
                Route::get('/runs', 'index')->middleware('can:dispatch.view')->name('runs.index');
                Route::post('/runs/{run}/order', 'reorder')->middleware('can:dispatch.manage')->name('runs.order');
                Route::delete('/stops/{stop}', 'drop')->middleware('can:dispatch.manage')->name('stops.drop');
                RunController::routes(['can:dispatch.view'], ['can:dispatch.manage']);
            });
            Route::controller(RiderController::class)->prefix('riders')->name('riders.')->group(function () {
                Route::get('/', 'index')->middleware('can:riders.view')->name('index');
                Route::get('/attendance', 'attendance')->middleware('can:riders.view')->name('attendance');
                Route::get('/new', 'create')->middleware('can:riders.manage')->name('create');
                Route::post('/', 'store')->middleware('can:riders.manage')->name('store');
                Route::get('/{rider}', 'show')->middleware('can:riders.view')->name('show');
                Route::middleware('can:riders.manage')->group(function () {
                    Route::get('/{rider}/edit', 'edit')->name('edit');
                    Route::put('/{rider}', 'update')->name('update');
                    Route::put('/{rider}/active', 'active')->name('active');
                    Route::post('/{rider}/invite', 'invite')->name('invite');
                    Route::post('/{rider}/shifts', 'plan')->name('shifts.store');
                    Route::delete('/{rider}/shifts/{shift}', 'cancelShift')->name('shifts.destroy');
                    Route::post('/{rider}/duty', 'duty')->name('duty');
                });
            });
            Route::controller(AppMessageController::class)->group(function () {
                Route::get('/app-messages', 'index')->middleware('can:dispatch.view')->name('app-messages.index');
                Route::get('/app-messages/{message}/{kind}', 'file')->middleware('can:dispatch.view')->whereIn('kind', ['signature', 'photo'])->name('app-messages.file');
                Route::post('/app-messages/{message}/retry', 'retry')->middleware('can:dispatch.manage')->name('app-messages.retry');
                Route::post('/app-messages/{message}/settle', 'settle')->middleware('can:dispatch.manage')->name('app-messages.settle');
                Route::get('/riders/{rider}/way', 'way')->middleware('can:dispatch.view')->name('riders.way');
                Route::delete('/riders/{rider}/phones/{device}', 'signOut')->middleware('can:riders.manage')->name('riders.phones.destroy');
            });
            Route::controller(VehicleController::class)->prefix('vehicles')->name('vehicles.')->group(function () {
                Route::get('/', 'index')->middleware('can:riders.view')->name('index');
                Route::post('/', 'store')->middleware('can:riders.manage')->name('store');
                Route::put('/{vehicle}', 'update')->middleware('can:riders.manage')->name('update');
            });
            Route::controller(HubController::class)->prefix('hub')->name('hub.')->group(function () {
                Route::middleware('can:hub.view')->group(function () {
                    Route::get('/bags', 'bags')->name('bags.index');
                    Route::get('/bags/{bag}', 'bag')->name('bags.show');
                    Route::get('/manifests', 'manifests')->name('manifests.index');
                    Route::get('/manifests/{manifest}', 'manifest')->name('manifests.show');
                    Route::get('/manifests/{manifest}/print', 'printManifest')->name('manifests.print');
                    Route::get('/manifests/{manifest}/items/{item}/photo', 'photo')->whereNumber('item')->name('manifests.photo');
                    Route::get('/trips', 'trips')->name('trips.index');
                    Route::get('/trips/{trip}', 'trip')->name('trips.show');
                });
                Route::middleware('can:shipments.handle')->group(function () {
                    Route::get('/receive', 'desk')->name('desk');
                    Route::post('/receive', 'receive')->name('receive');
                    Route::post('/bags', 'storeBag')->name('bags.store');
                    Route::post('/bags/{bag}/scan', 'scanBag')->name('bags.scan');
                    Route::delete('/bags/{bag}/items/{item}', 'unscanBag')->whereNumber('item')->name('bags.remove');
                    Route::post('/bags/{bag}/seal', 'seal')->name('bags.seal');
                    Route::post('/bags/{bag}/reopen', 'reopen')->name('bags.reopen');
                    Route::post('/bags/{bag}/empty', 'emptyBag')->name('bags.empty');
                    Route::post('/manifests', 'storeManifest')->name('manifests.store');
                    Route::post('/manifests/{manifest}/scan', 'scanManifest')->name('manifests.scan');
                    Route::delete('/manifests/{manifest}/items/{item}', 'unscanManifest')->whereNumber('item')->name('manifests.remove');
                    Route::delete('/manifests/{manifest}', 'discardManifest')->name('manifests.destroy');
                    Route::post('/manifests/{manifest}/dispatch', 'dispatch')->name('manifests.dispatch');
                    Route::post('/manifests/{manifest}/receive', 'receiveManifest')->name('manifests.receive');
                    Route::post('/manifests/{manifest}/finish', 'finishManifest')->name('manifests.finish');
                    Route::post('/manifests/{manifest}/items/{item}', 'settle')->whereNumber('item')->middleware('can:hub.settle')->name('manifests.settle');
                    Route::post('/trips', 'storeTrip')->name('trips.store');
                    Route::post('/trips/{trip}/stops/{stop}/{step}', 'moveTrip')->whereNumber('stop')->whereIn('step', ['depart', 'arrive'])->name('trips.move');
                    Route::post('/trips/{trip}/cancel', 'cancelTrip')->name('trips.cancel');
                });
            });
            Route::post('/live/auth', fn (Request $request) => Broadcast::auth($request))->name('live.auth');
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
            Route::controller(ContactImportController::class)->middleware('can:merchants.manage')->name('contacts.')->group(function () {
                Route::get('/merchants/import', 'create')->name('create');
                Route::post('/merchants/import', 'store')->name('store');
                Route::get('/merchants/import/{kind}.csv', 'template')->whereIn('kind', ['merchants', 'customers'])->name('template');
            });
            Route::controller(MerchantController::class)->prefix('merchants')->name('merchants.')->group(function () {
                Route::get('/', 'index')->middleware('can:merchants.view')->name('index');
                Route::get('/new', 'create')->middleware('can:merchants.manage')->name('create');
                Route::post('/', 'store')->middleware('can:merchants.manage')->name('store');
                Route::get('/{merchant}', 'show')->middleware('can:merchants.view')->name('show');
                Route::get('/{merchant}/edit', 'edit')->middleware('can:merchants.manage')->name('edit');
                Route::put('/{merchant}', 'update')->middleware('can:merchants.manage')->name('update');
                Route::put('/{merchant}/status', 'decide')->middleware('can:merchants.approve')->name('decide');
                Route::get('/{merchant}/documents/{document}', 'document')->middleware('can:merchants.approve')->name('documents.show');
                Route::put('/{merchant}/documents/{document}', 'review')->middleware('can:merchants.approve')->name('documents.review');
                Route::delete('/{merchant}/keys/{key}', [PortalApiController::class, 'revokeFor'])->middleware('can:merchants.manage')->name('keys.revoke');
                Route::post('/{merchant}/people', [TeamController::class, 'storeFor'])->middleware('can:merchants.manage')->name('people.store');
            });
            // Each kind of request also needs the permission of the step it leads to.
            Route::get('/requests', [RequestController::class, 'index'])->middleware('can:shipments.view')->name('requests.index');
            Route::post('/requests/{merchantRequest}', [RequestController::class, 'decide'])->middleware('can:shipments.view')->name('requests.decide');
            Route::prefix('website')->name('website.')->group(function () {
                Route::controller(WebsitePageController::class)->prefix('pages')->name('pages.')->group(function () {
                    Route::get('/', 'index')->middleware('can:website.view')->name('index');
                    Route::get('/{page}/preview', 'preview')->middleware('can:website.view')->name('preview');
                    Route::middleware('can:website.manage')->group(function () {
                        Route::post('/', 'store')->name('store');
                        Route::get('/{page}', 'edit')->name('edit');
                        Route::put('/{page}', 'update')->name('update');
                        Route::delete('/{page}', 'destroy')->name('destroy');
                    });
                });
                Route::controller(WebsiteMediaController::class)->prefix('images')->name('media.')->middleware('can:website.manage')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('/', 'store')->name('store');
                    Route::delete('/{file}', 'destroy')->name('destroy');
                });
                Route::controller(WebsiteSettingsController::class)->group(function () {
                    Route::get('/settings', 'edit')->middleware('can:website.view')->name('settings');
                    Route::put('/settings', 'update')->middleware('can:website.manage')->name('settings.update');
                    Route::post('/languages', 'language')->middleware('can:website.manage')->name('languages');
                    Route::get('/menus', 'menus')->middleware('can:website.manage')->name('menus');
                    Route::put('/menus', 'saveMenus')->middleware('can:website.manage')->name('menus.update');
                });
                Route::controller(DomainController::class)->prefix('domains')->name('domains.')->middleware('can:domains.manage')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
                    Route::post('/{domain}/check', 'check')->middleware('throttle:30,1')->name('check');
                    Route::put('/{domain}/primary', 'primary')->name('primary');
                    Route::delete('/{domain}', 'destroy')->name('destroy');
                });
                Route::controller(WebsiteListController::class)->prefix('{list}')->whereIn('list', array_keys(SiteLists::all()))->name('lists.')->group(function () {
                    Route::get('/', 'index')->middleware('can:website.view')->name('index');
                    Route::middleware('can:website.manage')->group(function () {
                        Route::get('/new', 'create')->name('create');
                        Route::post('/', 'store')->name('store');
                        Route::get('/{entry}', 'edit')->name('edit');
                        Route::put('/{entry}', 'update')->name('update');
                        Route::delete('/{entry}', 'destroy')->name('destroy');
                    });
                });
            });
            Route::controller(SlaController::class)->prefix('promises')->name('sla.')->group(function () {
                Route::get('/', 'index')->middleware('can:shipments.view')->name('index');
                Route::get('/rules', 'policies')->middleware('can:operations.view')->name('policies');
                Route::middleware('can:operations.manage')->group(function () {
                    Route::get('/rules/new', 'form')->name('create');
                    Route::post('/rules', 'save')->name('store');
                    Route::get('/rules/{policy}', 'form')->name('edit');
                    Route::put('/rules/{policy}', 'save')->name('update');
                });
            });
            Route::controller(BorderRulesController::class)->prefix('operations/customs')->name('operations.')->group(function () {
                Route::get('/', 'index')->middleware('can:operations.view')->name('customs');
                Route::name('customs.')->middleware('can:operations.manage')->group(function () {
                    Route::post('/goods', 'restrict')->name('restrict');
                    Route::delete('/goods/{rule}', 'allow')->name('allow');
                    Route::post('/rates', 'rate')->name('rate');
                    Route::delete('/rates/{rate}', 'dropRate')->name('drop-rate');
                });
            });
            Route::prefix('support')->name('support.')->middleware('can:tickets.view')->group(function () {
                Route::controller(SupportRulesController::class)->prefix('rules')->middleware('can:tickets.manage')->group(function () {
                    Route::get('/', 'edit')->name('rules');
                    Route::put('/', 'update')->name('rules.update');
                });
                Route::controller(TicketController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::middleware('can:tickets.answer')->group(function () {
                        Route::get('/new', 'create')->name('create');
                        Route::post('/', 'store')->name('store');
                        Route::post('/{ticket}/messages', 'write')->name('write');
                        Route::put('/{ticket}', 'update')->name('update');
                        Route::post('/{ticket}/claims', 'claim')->name('claim');
                    });
                    Route::get('/{ticket}', 'show')->name('show');
                    Route::get('/{ticket}/files/{file}', 'file')->name('file');
                });
            });
            Route::controller(ClaimController::class)->prefix('claims')->name('claims.')->middleware('can:tickets.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/{claim}/decide', 'decide')->middleware('can:claims.decide')->name('decide');
                Route::post('/{claim}/pay', 'pay')->middleware('can:claims.pay')->name('pay');
                Route::post('/{claim}/take-back', 'unpay')->middleware('can:claims.pay')->name('unpay');
            });
            Route::controller(HandoverController::class)->prefix('shipments/{shipment}/carrier')->name('shipments.carrier.')->middleware('can:carriers.handover')->group(function () {
                Route::get('/', 'create')->name('create');
                Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
                Route::get('/rates/{account}', 'rates')->middleware('throttle:120,1')->name('rates');

                foreach (['again', 'found', 'leave', 'typed', 'sync', 'cancel', 'end'] as $step) {
                    Route::post("/{handover}/{$step}", $step)->middleware('throttle:60,1')->name($step);
                }

                Route::get('/{handover}/label', 'label')->name('label');
            });
            Route::controller(CustomsController::class)->prefix('shipments/{shipment}/customs')->name('shipments.customs.')->middleware('can:shipments.view')->group(CustomsController::routes(...));
            Route::controller(OperationsController::class)->prefix('operations')->name('operations.')->group(function () {
                Route::middleware('can:operations.manage')->group(function () {
                    Route::get('/services/new', 'service')->name('service.create');
                    Route::post('/services', 'storeService')->name('service.store');
                    Route::put('/services/{service}', 'updateService')->name('service.update');
                    Route::post('/categories', 'storeCategory')->name('categories.store');
                    Route::put('/categories/{category}', 'updateCategory')->name('categories.update');
                    Route::put('/online', 'updateOnline')->name('online.update');
                    Route::put('/numbers', 'updateNumbers')->name('numbers.update');
                    Route::get('/statuses/new', 'status')->name('status.create');
                    Route::post('/statuses', 'storeStatus')->name('status.store');
                    Route::put('/statuses/{status}', 'updateStatus')->name('status.update');
                    Route::delete('/statuses/{status}', 'destroyStatus')->name('status.destroy');
                });
                Route::middleware('can:operations.view')->group(function () {
                    Route::get('/services', 'services')->name('services');
                    Route::get('/services/{service}', 'service')->name('service');
                    Route::get('/online', 'online')->name('online');
                    Route::get('/numbers', 'numbers')->name('numbers');
                    Route::get('/statuses', 'statuses')->name('statuses');
                    Route::get('/statuses/{status}', 'status')->name('status');
                });
            });
            Route::controller(CashController::class)->prefix('cash')->name('cash.')->middleware('can:cash.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/transfers', 'transfers')->name('transfers.index');
                Route::get('/transfers/{transfer}', 'transfer')->name('transfers.show');
                // Who may count depends on where the money goes, which the controller checks.
                Route::post('/transfers/{transfer}/count', 'count')->name('count');
                Route::post('/take', 'take')->middleware('can:cash.handle')->name('take');
                Route::post('/send', 'send')->middleware('can:cash.handle')->name('send');
                Route::post('/differences/{difference}', 'decide')->middleware('can:cash.settle')->name('decide');
                Route::post('/senders/{collection}', 'paySender')->middleware('can:payments.record')->name('sender');
                Route::post('/riders/{rider}/pay', 'payRider')->middleware('can:payments.record')->name('rider');
            });
            Route::controller(SettlementController::class)->middleware('can:settlements.view')->group(function () {
                Route::prefix('settlements')->name('settlements.')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/banks', 'banks')->name('banks');
                    Route::post('/banks/{account}', 'check')->middleware('can:settlements.approve')->name('banks.check');
                    Route::get('/new/{merchant}', 'create')->middleware('can:settlements.prepare')->name('create');
                    Route::post('/new/{merchant}', 'store')->middleware('can:settlements.prepare')->name('store');
                    Route::post('/batch', 'batch')->middleware('can:settlements.prepare')->name('batch');
                    Route::get('/{settlement}', 'show')->name('show');
                    Route::get('/{settlement}/pdf', 'pdf')->name('pdf');
                    Route::post('/{settlement}/approve', 'approve')->middleware('can:settlements.approve')->name('approve');
                    Route::post('/{settlement}/discard', 'discard')->middleware('can:settlements.prepare')->name('discard');
                    Route::post('/{settlement}/pay', 'pay')->middleware('can:settlements.pay')->name('pay');
                });
                Route::prefix('payouts')->name('payouts.')->group(function () {
                    Route::get('/', 'payouts')->name('index');
                    Route::middleware('can:settlements.pay')->group(function () {
                        Route::post('/export', 'export')->name('export');
                        Route::post('/{payout}/confirm', 'confirm')->name('confirm');
                        Route::post('/{payout}/fail', 'fail')->name('fail');
                    });
                });
            });
            Route::controller(InvoiceController::class)->prefix('invoices')->name('invoices.')->middleware('can:invoices.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/receipts/{payment}', 'receipt')->name('receipt');
                Route::get('/{invoice}', 'show')->name('show');
                Route::get('/{invoice}/pdf', 'pdf')->name('pdf');
                Route::post('/{invoice}/notes', 'note')->middleware('can:invoices.manage')->name('note');
            });
            Route::controller(MerchantAccountController::class)->prefix('merchants/{merchant}/account')->name('merchants.account')->middleware('can:invoices.view')->group(function () {
                Route::get('/', 'show');
                Route::put('/terms', 'terms')->middleware('can:invoices.manage')->name('.terms');
                Route::post('/invoice', 'invoice')->middleware('can:invoices.manage')->name('.invoice');
                Route::post('/payments', 'pay')->middleware('can:payments.record')->name('.pay');
                Route::post('/payments/{payment}/reverse', 'reverse')->middleware('can:finance.post')->name('.reverse');
                Route::post('/refund', 'refund')->middleware('can:settlements.pay')->name('.refund');
            });
            Route::controller(BooksController::class)->prefix('accounts')->name('books.')->middleware('can:finance.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/journal', 'journal')->name('journal');
                Route::get('/journal/{entry}', 'entry')->name('entry');
                Route::get('/expenses', 'expenses')->name('expenses');
                Route::get('/expenses/{expense}/receipt', 'receipt')->name('expenses.receipt');
                Route::get('/banks', 'banks')->name('banks');
                Route::get('/check', 'check')->name('check');
                Route::middleware('can:finance.post')->group(function () {
                    Route::get('/new', 'create')->name('create');
                    Route::post('/journal', 'store')->name('store');
                    Route::post('/transfer', 'move')->name('move');
                    Route::post('/journal/{entry}/reverse', 'reverse')->name('reverse');
                    Route::post('/expenses', 'spend')->name('expenses.store');
                    Route::post('/expenses/{expense}/pay', 'payBill')->name('expenses.pay');
                    Route::post('/expenses/{expense}/reverse', 'undoExpense')->name('expenses.reverse');
                });
                Route::middleware('can:finance.close')->group(function () {
                    Route::post('/', 'saveAccount')->name('account.store');
                    Route::put('/account/{account}', 'saveAccount')->name('account.update');
                    Route::post('/banks', 'saveBank')->name('banks.store');
                    Route::put('/banks/{bank}', 'saveBank')->name('banks.update');
                    Route::put('/settings', 'settings')->name('settings');
                    Route::post('/close', 'close')->name('close');
                });
            });
            Route::controller(PricingController::class)->prefix('prices')->name('prices.')->middleware('can:pricing.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/calculator', 'calculator')->name('calculator');
                Route::get('/areas', 'areas')->name('areas');
                Route::get('/taxes', 'taxes')->name('taxes');
                Route::get('/promotions', 'promotions')->name('promotions');
                Route::get('/currencies', 'currencies')->name('currencies');
                Route::middleware('can:pricing.manage')->group(function () {
                    Route::post('/', 'store')->name('store');
                    Route::get('/areas/new', 'area')->name('area.create');
                    Route::post('/areas', 'saveArea')->name('area.store');
                    Route::put('/areas/{zone}', 'saveArea')->name('area.update');
                    Route::delete('/areas/{zone}', 'destroyArea')->name('area.destroy');
                    Route::put('/lists/{card}/active', 'active')->name('active');
                    Route::post('/lists/{card}/draft', 'draft')->name('draft');
                    Route::put('/versions/{version}', 'save')->name('version.save');
                    Route::delete('/versions/{version}', 'discard')->name('version.discard');
                });
                // What changes the price of the next booking.
                Route::middleware('can:pricing.publish')->group(function () {
                    Route::post('/versions/{version}/publish', 'publish')->name('version.publish');
                    Route::post('/taxes', 'storeTax')->name('tax.store');
                    Route::put('/taxes/{tax}', 'endTax')->name('tax.end');
                    Route::post('/promotions', 'storePromotion')->name('promotion.store');
                    Route::put('/promotions/{promotion}', 'togglePromotion')->name('promotion.toggle');
                    Route::post('/currencies', 'storeCurrency')->name('currency.store');
                });
                Route::get('/areas/{zone}', 'area')->name('area');
                Route::get('/lists/{card}', 'show')->name('show');
                Route::get('/versions/{version}', 'version')->name('version');
                Route::get('/versions/{version}/try', 'tryOut')->name('try');
            });
            Route::controller(ReportController::class)->prefix('reports')->name('reports.')->middleware('can:reports.view')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/exports/{export}', 'download')->middleware('can:reports.export')->name('download');
                Route::get('/{report}', 'show')->name('show');
                Route::post('/{report}/export', 'export')->middleware('can:reports.export')->name('export');
            });

            Route::get('/subscription', [SubscriptionController::class, 'show'])->name('subscription');
            Route::controller(SubscriptionController::class)->prefix('subscription')->name('subscription.')->group(function () {
                Route::middleware('can:subscription.view')->group(function () {
                    Route::get('/invoices', 'invoices')->name('invoices');
                    Route::get('/invoices/{invoice}', 'invoice')->name('invoice');
                    Route::get('/invoices/{invoice}/pdf', 'pdf')->name('pdf');
                    Route::get('/add-ons', 'addons')->name('addons');
                });
                Route::middleware('can:subscription.manage')->group(function () {
                    Route::get('/plans', 'plans')->name('plans');
                    Route::get('/plans/preview', 'preview')->name('preview');
                    Route::post('/plan', 'change')->name('change');
                    Route::post('/plan/keep', 'keepPlan')->name('keep-plan');
                    Route::post('/cancel', 'cancel')->name('cancel');
                    Route::post('/keep', 'keep')->name('keep');
                    Route::post('/add-ons/{addon}', 'buy')->name('buy');
                    Route::put('/add-ons/{held}/renewal', 'renewal')->name('renewal');
                    Route::post('/coupon', 'coupon')->middleware('throttle:20,1')->name('coupon');
                    Route::put('/billing-details', 'profile')->name('profile');
                    Route::post('/invoices/{invoice}/pay', 'pay')->middleware('throttle:10,1')->name('pay');
                    Route::delete('/card', 'forgetCard')->name('card');
                });
            });
            Route::controller(PlatformSupportController::class)->prefix('platform-support')->name('platform-support.')->middleware('can:platform_support.use')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->middleware('throttle:20,60')->name('store');
                Route::get('/{ticket}', 'show')->name('show');
                Route::post('/{ticket}', 'reply')->middleware('throttle:30,60')->name('reply');
                Route::get('/{ticket}/files/{message}', 'file')->name('file');
            });
            Route::get('/audit', [CompanyRecordsController::class, 'audit'])->middleware('can:audit.view')->name('audit');
            Route::get('/support-access', [CompanyRecordsController::class, 'supportAccess'])->middleware('can:support_access.view')->name('support-access');
            Route::post('/support-access/{grant}', [CompanyRecordsController::class, 'decideSupport'])->middleware('can:support_access.manage')->name('support-access.decide');
        });
    });

    require __DIR__.'/portal.php';

    Route::prefix('{locale}')->whereIn('locale', array_keys(config('platform.site_locales')))->middleware(UseLanguage::class)->name('site.local.')->group(__DIR__.'/site.php');
    Route::middleware(UseLanguage::class)->name('site.')->group(__DIR__.'/site.php');

    // Pages the company made itself, and standard ones without a form. Last, so nothing is hidden behind it.
    Route::get('/{locale}/{slug}', [PageController::class, 'show'])->whereIn('locale', array_keys(config('platform.site_locales')))->where('slug', '[a-z0-9-]+')->middleware(UseLanguage::class)->name('site.local.page');
    Route::get('/{slug}', [PageController::class, 'show'])->where('slug', '[a-z0-9-]+')->middleware(UseLanguage::class)->name('site.page');
});
