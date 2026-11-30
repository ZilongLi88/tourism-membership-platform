<?php

use App\Http\Controllers\Authentication\CustomerLoginController;
use App\Http\Controllers\Authentication\CustomerRegistrationController;
use App\Http\Controllers\Authentication\CustomerSessionController;
use App\Http\Controllers\Authentication\OperatorLoginController;
use App\Http\Controllers\Authentication\OperatorSessionController;
use App\Http\Middleware\CustomerLoginEntry;
use App\Http\Middleware\OperatorLoginEntry;
use App\Http\Middleware\RegistrationEntry;
use Illuminate\Support\Facades\Route;

// /login (login), /register (register) and logout retain framework names when implemented.
// Recovery stays portal-specific: auth.customer.recovery.* / auth.operator.recovery.*.
Route::name('auth.customer.')->group(function (): void {
    // A2/A3: Customer authentication and registration; no A0 endpoints.
    Route::name('recovery.')->group(function (): void {
        // A4: Customer phone-based recovery only.
    });
});
Route::prefix('admin')->name('auth.operator.')->group(function (): void {
    // A1: Operator authentication; no A0 endpoints.
    Route::name('recovery.')->group(function (): void {
        // A1/A4: Separate Operator recovery contract.
    });
});

Route::middleware(OperatorLoginEntry::class)->group(function (): void {
    Route::get('/admin/login', [OperatorLoginController::class, 'create'])->name('admin.login');
    Route::post('/admin/login', [OperatorLoginController::class, 'store'])->name('auth.operator.login.store');
});

// Do not require Admin capability/verified email merely to leave an Operator session.
Route::post('/admin/logout', [OperatorSessionController::class, 'destroy'])->name('admin.logout');

Route::middleware(CustomerLoginEntry::class)->group(function (): void {
    Route::get('/login', [CustomerLoginController::class, 'create'])->name('login');
    Route::post('/login', [CustomerLoginController::class, 'store'])->name('auth.customer.login.store');
    Route::post('/login/disambiguate', [CustomerLoginController::class, 'disambiguate'])->name('auth.customer.login.disambiguate');
});

// Ownership-only logout; no enrollment or Member business eligibility checks.
Route::post('/logout', [CustomerSessionController::class, 'destroy'])->name('logout');

// Local/test-only A3 enrollment; middleware fails closed without approved delivery.
Route::middleware(RegistrationEntry::class)->group(function (): void {
    $controller = CustomerRegistrationController::class;
    Route::get('/register', [$controller, 'create'])->name('register')->block();
    Route::post('/register', [$controller, 'store'])->name('auth.customer.registration.store')->block();
    Route::post('/register/restart', [$controller, 'restart'])->name('auth.customer.registration.restart')->block();
    Route::post('/register/otp', [$controller, 'send'])->name('auth.customer.registration.otp.store')->block();
    Route::post('/register/otp/verify', [$controller, 'verify'])->name('auth.customer.registration.otp.verify')->block();
    Route::post('/register/complete', [$controller, 'complete'])->name('auth.customer.registration.complete')->block();
});
