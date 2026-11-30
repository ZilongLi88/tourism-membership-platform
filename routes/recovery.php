<?php

use App\Http\Controllers\Authentication\AssistedRecoveryController;
use App\Http\Controllers\Authentication\CustomerRecoveryController;
use App\Http\Middleware\AssistedRecoveryEntry;
use App\Http\Middleware\RecoveryEntry;
use Illuminate\Support\Facades\Route;

Route::prefix('recovery')->name('auth.customer.recovery.')->middleware(RecoveryEntry::class)->group(function (): void {
    $controller = CustomerRecoveryController::class;
    Route::get('/', [$controller, 'create'])->name('create')->block();
    foreach (['identity', 'disambiguate', 'help', 'restart', 'send', 'verify', 'reset'] as $action) {
        Route::post('/'.$action, [$controller, $action])->name($action)->block();
    }
});

// Separate attended identity authority; never relax the phone-OTP entry middleware.
Route::prefix('recovery/assisted')->name('auth.customer.assisted.')->middleware(AssistedRecoveryEntry::class)->group(function (): void {
    $controller = AssistedRecoveryController::class;
    Route::get('/', [$controller, 'create'])->name('create')->block();
    Route::post('/', [$controller, 'start'])->name('start')->block();
    Route::post('/reset', [$controller, 'reset'])->name('reset')->block();
});
