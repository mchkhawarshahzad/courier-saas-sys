<?php

use App\Modules\Api\Http\PortalApiController;
use App\Modules\Customs\Http\CustomsController;
use App\Modules\Dispatch\Http\ProofController;
use App\Modules\Dispatch\Http\RiderAreaController;
use App\Modules\Dispatch\Http\RunController;
use App\Modules\Finance\Http\CashController;
use App\Modules\Finance\Http\InvoiceController;
use App\Modules\Finance\Http\PortalFinanceController;
use App\Modules\Finance\Http\SettlementController;
use App\Modules\Identity\Http\PasswordController;
use App\Modules\Identity\Http\ProfileController;
use App\Modules\Identity\Http\SignInController;
use App\Modules\Identity\Http\TwoFactorController;
use App\Modules\Merchants\Http\Portal\AddressController;
use App\Modules\Merchants\Http\Portal\BusinessController;
use App\Modules\Merchants\Http\Portal\PortalBookingController;
use App\Modules\Merchants\Http\Portal\PortalController;
use App\Modules\Merchants\Http\Portal\PortalImportController;
use App\Modules\Merchants\Http\Portal\PortalRequestController;
use App\Modules\Merchants\Http\Portal\TeamController;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Messaging\Http\InboxController;
use App\Modules\Privacy\Http\OwnDataController;
use App\Modules\Reports\Http\ReportController;
use App\Modules\Returns\Http\ReturnController;
use App\Modules\Shipments\Http\ShipmentController;
use App\Modules\Shops\Http\ShopController;
use App\Modules\Support\Http\CustomerTicketController;
use App\Modules\Website\Http\AccountController;
use App\Modules\Website\Http\EnsureOwnArea;
use App\Modules\Website\Http\UseLanguage;
use Illuminate\Support\Facades\Route;

/* The merchant portal and the customer account, both behind a sign-in on the website. */

$signIn = function () {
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
};
$own = function () {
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
};
$addresses = function () {
    Route::get('/', 'index')->name('index');
    Route::get('/new', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/{address}', 'edit')->name('edit');
    Route::put('/{address}', 'update')->name('update');
    Route::delete('/{address}', 'destroy')->name('destroy');
};
$messages = function () {
    Route::get('/', 'index')->name('index');
    Route::post('/read', 'readAll')->name('read');
    Route::get('/settings', 'choices')->name('choices');
    Route::put('/settings', 'save')->name('choices.update');
    Route::post('/push', 'subscribe')->middleware('throttle:20,1')->name('push');
    Route::delete('/push', 'unsubscribe')->name('push.remove');
    Route::get('/{message}', 'open')->name('open');
};
$support = function () {
    Route::get('/', 'index')->name('index');
    Route::get('/new', 'create')->name('create');
    Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
    Route::get('/{ticket}', 'show')->name('show');
    Route::post('/{ticket}', 'write')->middleware('throttle:20,1')->name('write');
    Route::post('/{ticket}/claims/{claim}/withdraw', 'withdraw')->name('withdraw');
    Route::get('/{ticket}/files/{file}', 'file')->name('file');
};
$guards = ['auth:web', 'auth.session', EnsureOwnArea::class];

Route::prefix('merchant')->name('portal.')->middleware(UseLanguage::class.':person')->group(function () use ($signIn, $own, $addresses, $messages, $support, $guards) {
    $signIn();

    Route::middleware($guards)->group(function () use ($own, $addresses, $messages, $support) {
        $own();
        Route::get('/', [PortalController::class, 'dashboard'])->name('dashboard');
        Route::controller(InboxController::class)->prefix('messages')->name('messages.')->group($messages);

        Route::controller(CustomerTicketController::class)->prefix('support')->name('support.')->middleware('can:portal.support')->group($support);

        Route::controller(ShopController::class)->prefix('shops')->name('shops.')->middleware('can:portal.shops')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
            Route::get('/opencart-extension', 'extension')->name('extension');
            Route::get('/{shop}', 'show')->name('show');
            Route::get('/{shop}/settings', 'edit')->name('edit');
            Route::put('/{shop}', 'update')->name('update');
            Route::delete('/{shop}', 'destroy')->name('destroy');
            Route::post('/{shop}/check', 'check')->middleware('throttle:20,1')->name('check');
            Route::post('/{shop}/pause', 'pause')->name('pause');
            Route::post('/{shop}/import', 'import')->middleware('throttle:10,1')->name('import');
            Route::post('/{shop}/orders', 'many')->name('orders.many');
            Route::get('/{shop}/orders/{order}', 'order')->name('orders.show');
            Route::put('/{shop}/orders/{order}', 'correct')->name('orders.update');
            Route::post('/{shop}/orders/{order}/tell', 'tell')->name('orders.tell');
            Route::get('/{shop}/log', 'log')->name('log');
        });

        Route::controller(PortalApiController::class)->prefix('api')->name('api.')->middleware('can:portal.api')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/log', 'log')->name('log');
            Route::post('/keys', 'storeKey')->name('keys.store');
            Route::delete('/keys/{key}', 'revokeKey')->name('keys.revoke');
            Route::prefix('webhooks')->name('webhooks.')->group(function () {
                Route::post('/', 'storeWebhook')->name('store');
                Route::get('/{webhook}', 'deliveries')->name('show');
                Route::put('/{webhook}', 'updateWebhook')->name('update');
                Route::delete('/{webhook}', 'removeWebhook')->name('destroy');
                Route::post('/{webhook}/secret', 'newSecret')->name('secret');
                Route::post('/{webhook}/ping', 'ping')->middleware('throttle:10,1')->name('ping');
                Route::post('/{webhook}/deliveries/{delivery}', 'again')->name('again');
            });
        });

        Route::middleware('can:portal.shipments')->group(function () {
            Route::get('/search', [PortalController::class, 'search'])->name('search');
            Route::get('/shipments', [PortalController::class, 'shipments'])->name('shipments.index');
            Route::get('/shipments/print/{document}', [ShipmentController::class, 'print'])->whereIn('document', ['labels', 'airway-bills'])->name('shipments.print');
            Route::get('/shipments/{shipment}', [PortalController::class, 'show'])->name('shipments.show');
            Route::controller(CustomsController::class)->prefix('shipments/{shipment}/customs')->name('shipments.customs.')->group(CustomsController::routes(...));
        });

        Route::middleware('can:portal.book')->group(function () {
            Route::controller(PortalBookingController::class)->group(function () {
                Route::get('/book', 'create')->name('book');
                Route::post('/book', 'store')->name('book.store');
                Route::post('/book/quote', 'quote')->name('book.quote');
                Route::get('/bulk', 'bulk')->name('bulk');
                Route::post('/bulk', 'storeBulk')->name('bulk.store');
            });
            // The address book is offered while booking, so whoever books may search it.
            Route::get('/recipients/search', [AddressController::class, 'search'])->name('recipients.search');
            Route::controller(PortalImportController::class)->prefix('imports')->name('imports.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('/template', 'template')->name('template');
                Route::get('/{import}', 'show')->name('show');
                Route::post('/{import}/confirm', 'confirm')->name('confirm');
                Route::post('/{import}/discard', 'discard')->name('discard');
                Route::get('/{import}/errors', 'errors')->name('errors');
            });
        });

        Route::controller(PortalRequestController::class)->prefix('requests')->name('requests.')->middleware('can:portal.requests')->group(function () {
            $kinds = array_keys(ShipmentRequest::KINDS);
            Route::get('/', 'index')->name('index');
            Route::get('/new/{kind}', 'create')->whereIn('kind', $kinds)->name('create');
            Route::post('/new/{kind}', 'store')->whereIn('kind', $kinds)->name('store');
            Route::post('/{merchantRequest}/withdraw', 'withdraw')->name('withdraw');
        });

        Route::middleware('can:portal.shipments')->group(function () {
            Route::get('/shipments/{shipment}/proofs/{proof}/{kind}', [ProofController::class, 'file'])->whereIn('kind', ['signature', 'photo'])->name('shipments.proofs.file');
            Route::get('/shipments/{shipment}/proofs/{proof}', [ProofController::class, 'pdf'])->name('shipments.proofs.pdf');
            Route::get('/returns', [ReturnController::class, 'mine'])->name('returns.index');
            Route::post('/returns/{return}', [ReturnController::class, 'answer'])->middleware('can:portal.requests')->name('returns.answer');
        });

        Route::middleware('can:portal.finance')->group(function () {
            Route::controller(PortalFinanceController::class)->group(function () {
                Route::get('/money', 'money')->name('money');
                Route::get('/settlements', 'settlements')->name('settlements.index');
                Route::get('/settlements/{settlement}', 'settlement')->name('settlements.show');
                Route::get('/prices', 'prices')->name('prices');
                Route::get('/bank', 'banks')->name('banks');
                Route::post('/bank', 'saveBank')->middleware(['can:portal.profile', 'throttle:10,10'])->name('banks.store');
            });
            Route::get('/settlements/{settlement}/pdf', [SettlementController::class, 'pdf'])->name('settlements.pdf');
            Route::controller(InvoiceController::class)->prefix('invoices')->name('invoices.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/receipts/{payment}', 'receipt')->name('receipt');
                Route::get('/{invoice}', 'show')->name('show');
                Route::get('/{invoice}/pdf', 'pdf')->name('pdf');
            });
        });

        Route::controller(AddressController::class)->middleware('can:portal.addresses')->group(function () use ($addresses) {
            Route::prefix('places')->name('places.')->group($addresses);
            Route::prefix('recipients')->name('recipients.')->group($addresses);
        });

        Route::controller(BusinessController::class)->prefix('business')->middleware('can:portal.profile')->group(function () {
            Route::get('/', 'edit')->name('business');
            Route::put('/', 'update')->name('business.update');
            Route::post('/documents', 'upload')->name('documents.store');
            Route::get('/documents/{document}', 'download')->name('documents.show');
            Route::delete('/documents/{document}', 'destroy')->name('documents.destroy');
        });

        Route::controller(TeamController::class)->prefix('team')->name('team.')->middleware('can:portal.team')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('/{person}', 'update')->name('update');
            Route::put('/{person}/active', 'active')->name('active');
            Route::post('/{person}/invite', 'resend')->name('invite');
        });

        Route::controller(ReportController::class)->prefix('reports')->name('reports.')->middleware('can:portal.reports')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/exports/{export}', 'download')->name('download');
            Route::get('/{report}', 'show')->name('show');
            Route::post('/{report}/export', 'export')->name('export');
        });
    });
});

Route::prefix('rider')->name('rider.')->middleware(UseLanguage::class.':person')->group(function () use ($signIn, $own, $guards) {
    $signIn();

    Route::middleware($guards)->group(function () use ($own) {
        $own();
        Route::controller(RiderAreaController::class)->group(function () {
            Route::get('/', 'today')->name('dashboard');
            Route::get('/history', 'history')->name('history');
            Route::post('/duty', 'duty')->name('duty');
            Route::post('/position', 'position')->middleware('throttle:30,1')->name('position');
        });
        Route::controller(CashController::class)->prefix('cash')->group(function () {
            Route::get('/', 'mine')->name('cash');
            Route::post('/', 'handIn')->name('cash.hand-in');
        });
        Route::get('/shipments/{shipment}/proofs/{proof}/{kind}', [ProofController::class, 'file'])->whereIn('kind', ['signature', 'photo'])->name('shipments.proofs.file');
        // The run decides whether it is this rider's own.
        Route::controller(RunController::class)->group(fn () => RunController::routes());
    });
});

Route::prefix('account')->name('account.')->middleware(UseLanguage::class.':person')->group(function () use ($signIn, $own, $addresses, $messages, $support, $guards) {
    $signIn();

    Route::middleware($guards)->group(function () use ($own, $addresses, $messages, $support) {
        $own();
        Route::get('/', [AccountController::class, 'index'])->name('dashboard');
        Route::controller(OwnDataController::class)->prefix('data')->name('data')->group(function () {
            Route::get('/', 'show');
            Route::post('/export', 'export')->middleware('throttle:signin')->name('.export');
            Route::post('/erase', 'erase')->middleware('throttle:signin')->name('.erase');
        });
        Route::controller(InboxController::class)->prefix('messages')->name('messages.')->group($messages);
        Route::controller(CustomerTicketController::class)->prefix('support')->name('support.')->group($support);
        Route::get('/shipments/print/{document}', [ShipmentController::class, 'print'])->whereIn('document', ['labels'])->name('shipments.print');
        Route::get('/shipments/{shipment}', [AccountController::class, 'show'])->name('shipments.show');
        Route::controller(CustomsController::class)->prefix('shipments/{shipment}/customs')->name('shipments.customs.')->group(CustomsController::routes(...));
        Route::controller(AddressController::class)->group(function () use ($addresses) {
            Route::get('/recipients/search', 'search')->name('recipients.search');
            Route::prefix('places')->name('places.')->group($addresses);
            Route::prefix('recipients')->name('recipients.')->group($addresses);
        });
    });
});
