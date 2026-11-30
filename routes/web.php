<?php

use App\Http\Controllers\PublicCatalog\TourController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// Stateless starter preview works before technical tables exist. Normal web
// routes added later retain the configured database session/cache middleware.
Route::inertia('/', 'welcome')
    ->withoutMiddleware([
        StartSession::class,
        PreventRequestForgery::class,
        ShareErrorsFromSession::class,
    ])
    ->name('home');

Route::name('public.')->group(function (): void {
    Route::get('/tours', [TourController::class, 'index'])->name('tours.index');
    Route::get('/tours/{tour}', [TourController::class, 'show'])->whereUuid('tour')->name('tours.show');
});

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
require __DIR__.'/member.php';
require __DIR__.'/recovery.php';
require __DIR__.'/booking-entry.php';
