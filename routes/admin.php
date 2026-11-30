<?php

use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\BookingCreateController;
use App\Http\Controllers\Admin\BookingFinancialController;
use App\Http\Controllers\Admin\BookingLifecycleController;
use App\Http\Controllers\Admin\CatalogAdminController;
use App\Http\Controllers\Admin\CustomerReadController;
use App\Http\Controllers\Admin\IdentityReviewController;
use App\Http\Controllers\Admin\MembershipAdminController;
use App\Http\Controllers\Admin\OperationalInboxController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\TravelController;
use App\Http\Controllers\Authentication\OperatorSessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('portal:admin')->scopeBindings()->group(function (): void {
    Route::get('/', [OperatorSessionController::class, 'home'])->middleware('auth.session')->name('home');
});

Route::prefix('admin/customers')->name('admin.customers.')->middleware(['portal:admin', 'auth.session'])->scopeBindings()->group(function (): void {
    $controller = CustomerReadController::class;
    Route::get('/', [$controller, 'index'])->name('index');
    Route::get('/{customer}', [$controller, 'show'])->whereUuid('customer')->name('show');
    foreach (['trips', 'participants', 'travel', 'membership', 'manual-vip', 'suns', 'referrals', 'referral-events', 'payments', 'refunds'] as $section) {
        Route::get('/{customer}/'.$section, [$controller, 'history'])->whereUuid('customer')->defaults('section', $section)->name($section.'.index');
        Route::get('/{customer}/'.$section.'/{record}', [$controller, 'record'])->whereUuid('customer')->whereUuid('record')->defaults('section', $section)->name($section.'.show');
    }
});

// A6-2 action routes are separate from the A6-1 read-only route names/contracts.
Route::prefix('admin')->middleware(['portal:admin', 'auth.session'])->scopeBindings()->group(function (): void {
    $controller = MembershipAdminController::class;
    Route::get('/customers/{customer}/membership/manage', [$controller, 'membership'])->whereUuid('customer')->name('admin.membership.show');
    Route::get('/customers/{customer}/history/import', [$controller, 'import'])->whereUuid('customer')->name('admin.history.import.show');
    Route::get('/customers/{customer}/history/{fact}/edit', [$controller, 'correction'])->whereUuid('customer')->whereUuid('fact')->name('admin.history.correct.show');
    Route::get('/settings', [$controller, 'settings'])->name('admin.settings.index');
    Route::post('/settings/vip-discount', [$controller, 'vipDiscount'])->name('admin.settings.vip-discount');
    foreach (['grant' => ['/customers/{customer}/manual-vip', 'admin.membership.grant'], 'reevaluate' => ['/customers/{customer}/membership/reevaluate', 'admin.membership.reevaluate'],
        'expiry' => ['/customers/{customer}/manual-vip/{grant}/evaluate-expiry', 'admin.membership.expiry'], 'import' => ['/customers/{customer}/history/import', 'admin.history.import'],
        'setting' => ['/settings/sun-value', 'admin.settings.sun-value']] as $action => [$path,$name]) {
        Route::post($path, [$controller, 'mutate'])->whereUuid('customer')->whereUuid('grant')->defaults('admin_action', $action)->name($name);
    }
    Route::patch('/customers/{customer}/history/{fact}', [$controller, 'mutate'])->whereUuid('customer')->whereUuid('fact')->defaults('admin_action', 'correct')->name('admin.history.correct');
});

Route::prefix('admin/customers')->middleware(['portal:admin', 'auth.session'])->scopeBindings()->group(function (): void {
    foreach (['enrollment', 'recovery'] as $kind) {
        Route::get('/{customer}/'.$kind, [IdentityReviewController::class, 'show'])->whereUuid('customer')->defaults('review_kind', $kind)->name('admin.review.'.$kind.'.show');
        Route::post('/{customer}/'.$kind, [IdentityReviewController::class, 'issue'])->whereUuid('customer')->defaults('review_kind', $kind)->name('admin.review.'.$kind.'.issue')->block();
    }
});

// A7-1 catalog only: no Booking creation or financial actions.
Route::prefix('admin')->name('admin.')->middleware(['portal:admin', 'auth.session'])->scopeBindings()->group(function (): void {
    $controller = CatalogAdminController::class;
    Route::get('/tours', [$controller, 'index'])->name('tours.index');
    Route::get('/departures', [$controller, 'index'])->name('departures.index');
    foreach (['tour.create' => ['/tours/create', '/tours', 'tours.create', 'tours.store'],
        'tour.amend' => ['/tours/{tour}/edit', '/tours/{tour}', 'tours.edit', 'tours.update'],
        'departure.create' => ['/tours/{tour}/departures/create', '/tours/{tour}/departures', 'departures.create', 'departures.store'],
        'departure.amend' => ['/departures/{departure}/edit', '/departures/{departure}', 'departures.edit', 'departures.update']] as $action => [$form, $submit, $formName, $submitName]) {
        Route::get($form, [$controller, 'form'])->whereUuid('tour')->whereUuid('departure')->defaults('catalog_action', $action)->name($formName);
        Route::match([str_ends_with($action, '.create') ? 'POST' : 'PATCH'], $submit, [$controller, 'mutate'])->whereUuid('tour')->whereUuid('departure')->defaults('catalog_action', $action)->name($submitName);
    }
    Route::get('/tours/{tour}', [$controller, 'show'])->whereUuid('tour')->name('tours.show');
    Route::get('/departures/{departure}', [$controller, 'show'])->whereUuid('departure')->name('departures.show');
    foreach (['publish', 'cancel'] as $action) {
        Route::post('/departures/{departure}/'.$action, [$controller, 'mutate'])->whereUuid('departure')->defaults('catalog_action', 'departure.'.$action)->name('departures.'.$action);
    }
});

// A7-2 creation only; session serialization protects server-owned reviewed intent.
Route::prefix('admin/bookings')->name('admin.bookings.')->middleware(['portal:admin', 'auth.session'])->group(function (): void {
    $controller = BookingCreateController::class;
    Route::get('/create/{intent?}', [$controller, 'form'])->whereUuid('intent')->name('create')->block();
    Route::get('/options', [$controller, 'options'])->name('options')->block();
    Route::post('/preview', [$controller, 'preview'])->name('preview')->block();
    Route::post('/', [$controller, 'store'])->name('store')->block();
});

// A7-3 bounded operations; creation and reviewed pricing keep their A7-2 routes.
Route::prefix('admin/bookings')->name('admin.bookings.')->middleware(['portal:admin', 'auth.session'])->group(function (): void {
    $controller = BookingLifecycleController::class;
    Route::get('/', [$controller, 'index'])->name('index');
    Route::get('/{booking}', [$controller, 'show'])->whereUuid('booking')->name('show');
    foreach (['confirm', 'cancel'] as $action) {
        Route::post('/{booking}/'.$action, [$controller, 'mutate'])->whereUuid('booking')->defaults('booking_action', $action)->name($action);
    }
    Route::post('/{booking}/participants/{participant}/cancel', [$controller, 'mutate'])->whereUuid('booking')->whereUuid('participant')->defaults('booking_action', 'participant.cancel')->name('participants.cancel');
});

// A9-1 verified receipts only; no refund or correction mutation route.
Route::prefix('admin/bookings')->middleware(['portal:admin', 'auth.session'])->group(function (): void {
    $controller = BookingFinancialController::class;
    Route::get('/{booking}/financials', [$controller, 'show'])->whereUuid('booking')->name('admin.bookings.financials')->block();
    Route::post('/{booking}/payments', [$controller, 'store'])->whereUuid('booking')->name('admin.bookings.payments.store')->block();
});

// A9-2 decision and evidence recording only; these actions never transfer money.
Route::prefix('admin/bookings/{booking}')->whereUuid('booking')->middleware(['portal:admin', 'auth.session'])->group(function (): void {
    $controller = RefundController::class;
    Route::get('/refunds', [$controller, 'index'])->name('admin.refunds.index');
    Route::get('/payments/{payment}/refunds', [$controller, 'sources'])->whereUuid('payment')->name('admin.refunds.sources');
    $form = '/payments/{payment}/participants/{participant}/refund';
    Route::get($form, [$controller, 'form'])->whereUuid('payment')->whereUuid('participant')->name('admin.refunds.create')->block();
    Route::post($form, [$controller, 'authorize'])->whereUuid('payment')->whereUuid('participant')->defaults('refund_action', 'authorize')->name('admin.refunds.authorize')->block();
    Route::get('/refunds/{refund}', [$controller, 'show'])->whereUuid('refund')->name('admin.refunds.show')->block();
    foreach (['execution', 'reconcile'] as $action) {
        Route::post('/refunds/{refund}/'.$action, [$controller, 'execute'])->whereUuid('refund')->defaults('refund_action', $action)->name('admin.refunds.'.$action)->block();
    }
});

// A10-1 factual attendance and service-owned settlement; no referral administration.
Route::prefix('admin/departures/{departure}/travel')->whereUuid('departure')->middleware(['portal:admin', 'auth.session'])->group(function (): void {
    $controller = TravelController::class;
    Route::get('/', [$controller, 'show'])->name('admin.travel.show')->block();
    foreach (['start', 'finalize'] as $action) {
        Route::post('/'.$action, [$controller, 'mutate'])->defaults('travel_action', $action)->name('admin.travel.'.$action)->block();
    }
    foreach (['attendance', 'settle'] as $action) {
        Route::post('/participants/{participant}/'.$action, [$controller, 'mutate'])->whereUuid('participant')->defaults('travel_action', $action)->name('admin.travel.'.$action)->block();
    }
    Route::get('/participants/{participant}/facts/{fact}', [$controller, 'correction'])->whereUuid('participant')->whereUuid('fact')->name('admin.travel.correction')->block();
    Route::post('/participants/{participant}/facts/{fact}', [$controller, 'correct'])->whereUuid('participant')->whereUuid('fact')->defaults('travel_action', 'correct')->name('admin.travel.correct')->block();
});

// A11-1 Admin Activities only. No Member mutation or operational inbox.
Route::prefix('admin/activities')->middleware(['portal:admin', 'auth.session'])->group(function (): void {
    $controller = ActivityController::class;
    Route::get('/', [$controller, 'index'])->name('admin.activities.index');
    Route::get('/create', [$controller, 'form'])->defaults('activity_action', 'create')->name('admin.activities.create')->block();
    Route::post('/', [$controller, 'mutate'])->defaults('activity_action', 'create')->name('admin.activities.store')->block();
    Route::get('/{activity}', [$controller, 'show'])->whereUuid('activity')->name('admin.activities.show');
    Route::get('/{activity}/customers', [$controller, 'customers'])->whereUuid('activity')->name('admin.activities.customers');
    foreach (['amend', 'publish', 'archive'] as $action) {
        Route::get('/{activity}/'.$action, [$controller, 'form'])->whereUuid('activity')->defaults('activity_action', $action)->name('admin.activities.'.$action.'.show')->block();
        Route::post('/{activity}/'.$action, [$controller, 'mutate'])->whereUuid('activity')->defaults('activity_action', $action)->name('admin.activities.'.$action)->block();
    }
    foreach (['confirm' => 'customers/{customer}/confirm', 'cancel' => 'registrations/{registration}/cancel'] as $action => $path) {
        Route::get('/{activity}/'.$path, [$controller, 'form'])->whereUuid('activity')->whereUuid($action === 'confirm' ? 'customer' : 'registration')->defaults('activity_action', $action)->name('admin.activities.'.$action.'.show')->block();
        Route::post('/{activity}/'.$path, [$controller, 'mutate'])->whereUuid('activity')->whereUuid($action === 'confirm' ? 'customer' : 'registration')->defaults('activity_action', $action)->name('admin.activities.'.$action)->block();
    }
});

// A11-3 read-only source projection; no inbox mutation authority.
Route::get('/admin/inbox', [OperationalInboxController::class, 'index'])->middleware(['portal:admin', 'auth.session'])->name('admin.inbox.index');
