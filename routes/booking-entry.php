<?php

use App\Http\Controllers\Booking\EntryController;
use App\Http\Controllers\Booking\ReviewController;
use App\Http\Middleware\BookingEntry;
use Illuminate\Support\Facades\Route;

foreach (['guest', 'member'] as $mode) {
    Route::middleware($mode === 'member' ? ['portal:member', 'auth.session', BookingEntry::class] : [BookingEntry::class])->group(function () use ($mode): void {
        $entry = $mode === 'member' ? '/member/departures/{departure}/booking' : '/booking/departures/{departure}';
        $intent = $mode === 'member' ? '/member/booking/{intent}' : '/booking/guest/{intent}';
        Route::get($entry, [EntryController::class, 'entry'])->whereUuid('departure')->name('booking-entry.'.$mode.'.entry');
        Route::post($entry, [EntryController::class, 'start'])->whereUuid('departure')->name('booking-entry.'.$mode.'.start')->block();
        Route::get($intent, [EntryController::class, 'show'])->whereUuid('intent')->name('booking-entry.'.$mode.'.show')->block();
        Route::get($intent.'/review', [ReviewController::class, 'show'])->whereUuid('intent')->name('booking-entry.'.$mode.'.review')->block();
        Route::post($intent.'/preview', [ReviewController::class, 'preview'])->whereUuid('intent')->name('booking-entry.'.$mode.'.preview')->block();
        Route::post($intent.'/confirm', [ReviewController::class, 'confirm'])->whereUuid('intent')->name('booking-entry.'.$mode.'.confirm')->block();
        Route::put($intent, [EntryController::class, 'update'])->whereUuid('intent')->name('booking-entry.'.$mode.'.update')->block();
    });
}
