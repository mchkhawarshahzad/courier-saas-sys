<?php

use App\Modules\Api\Http\AccountApiController;
use App\Modules\Api\Http\Idempotent;
use App\Modules\Api\Http\RequireScope;
use App\Modules\Api\Http\ShipmentApiController;
use App\Modules\Api\Http\WebhookApiController;
use App\Modules\Customs\Http\CustomsController;
use App\Modules\Shops\Http\OrderApiController;
use Illuminate\Support\Facades\Route;

/* Version 1 of the API for merchants' own programs. Within a version only additions are made; app/Modules/Api/openapi.php describes it. */

$scope = fn (string $scope) => RequireScope::class.':'.$scope;

Route::get('/me', [AccountApiController::class, 'me'])->name('me');

Route::controller(ShipmentApiController::class)->prefix('shipments')->name('shipments.')->group(function () use ($scope) {
    Route::middleware([$scope('shipments.write'), Idempotent::class])->group(function () {
        Route::post('/', 'store')->name('store');
        Route::post('/bulk', 'bulk')->name('bulk');
        Route::post('/{number}/cancel', 'cancel')->name('cancel');
    });
    Route::put('/{number}/customs', 'declare')->middleware($scope('shipments.write'))->name('customs.update');
    Route::middleware($scope('shipments.read'))->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{number}', 'show')->name('show');
        Route::get('/{number}/tracking', 'tracking')->name('tracking');
        Route::get('/{number}/label', 'label')->name('label');
        Route::get('/{number}/proof', 'proof')->name('proof');
        Route::get('/{number}/proof/{file}', 'proofFile')->whereIn('file', ['pdf', 'signature', 'photo'])->name('proof.file');
        Route::get('/{number}/customs', 'customs')->name('customs');
        Route::get('/{number}/customs/{paper}', 'customsPaper')->whereIn('paper', CustomsController::PAPERS)->name('customs.paper');
    });
});

Route::controller(AccountApiController::class)->group(function () use ($scope) {
    Route::middleware($scope('rates.read'))->group(function () {
        Route::post('/rates', 'rates')->name('rates');
        Route::get('/services', 'services')->name('services');
        Route::get('/branches', 'branches')->name('branches');
    });
    Route::middleware($scope('requests.write'))->group(function () {
        Route::get('/addresses', 'addresses')->name('addresses');
        Route::post('/pickups', 'pickup')->middleware(Idempotent::class)->name('pickups.store');
        Route::get('/requests/{id}', 'request')->name('requests.show');
    });
    Route::middleware($scope('finance.read'))->group(function () {
        Route::get('/cod-collections', 'collections')->name('collections');
        Route::get('/statement', 'statement')->name('statement');
        Route::get('/settlements', 'settlements')->name('settlements.index');
        Route::get('/settlements/{id}', 'settlement')->name('settlements.show');
        Route::get('/invoices', 'invoices')->name('invoices.index');
        Route::get('/invoices/{id}', 'invoice')->name('invoices.show');
        Route::get('/invoices/{id}/pdf', 'invoicePdf')->name('invoices.pdf');
    });
});

Route::controller(OrderApiController::class)->prefix('orders')->name('orders.')->middleware($scope('orders.write'))->group(function () {
    Route::post('/', 'store')->middleware(Idempotent::class)->name('store');
    Route::get('/{id}', 'show')->name('show');
    Route::post('/{id}/cancel', 'cancel')->middleware(Idempotent::class)->name('cancel');
});

Route::controller(WebhookApiController::class)->prefix('webhooks')->name('webhooks.')->middleware($scope('webhooks.manage'))->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware(Idempotent::class)->name('store');
    Route::delete('/{id}', 'destroy')->name('destroy');
});

// Inside the group, so that an unknown address is answered in the shape of the API too.
Route::any('/{any?}', fn () => abort(404))->where('any', '.*')->name('missing');
