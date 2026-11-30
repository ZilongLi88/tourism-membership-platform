<?php

use App\Http\Controllers\Authentication\CustomerProfileController;
use App\Http\Controllers\Member\CommunityController;
use App\Http\Controllers\Member\PortalController;
use Illuminate\Support\Facades\Route;

Route::prefix('member')->name('member.')->middleware(['portal:member', 'auth.session'])->scopeBindings()->group(function (): void {
    Route::get('/', [PortalController::class, 'home'])->name('home');
    Route::get('/trips', [PortalController::class, 'trips'])->name('trips.index');
    Route::get('/trips/{booking}', [PortalController::class, 'trip'])->whereUuid('booking')->name('trips.show');
    Route::get('/membership', [PortalController::class, 'membership'])->name('membership.show');
    Route::get('/activities', [CommunityController::class, 'activities'])->name('activities.index');
    Route::get('/activities/{activity}', [CommunityController::class, 'activity'])->whereUuid('activity')->name('activities.show')->block();
    Route::post('/activities/{activity}/confirm', [CommunityController::class, 'confirmActivity'])->whereUuid('activity')->name('activities.confirm')->block();
    Route::get('/notifications', [CommunityController::class, 'inbox'])->name('notifications.index');
    Route::get('/notifications/{notification}', [CommunityController::class, 'notification'])->whereUuid('notification')->name('notifications.show')->block();
    Route::patch('/notifications/{notification}/read', [CommunityController::class, 'markRead'])->whereUuid('notification')->name('notifications.read')->block();
    Route::get('/suns', [PortalController::class, 'suns'])->name('suns.index');
});

Route::prefix('member/profile')->name('member.profile.')->middleware(['portal:member', 'auth.session'])->scopeBindings()->group(function (): void {
    $controller = CustomerProfileController::class;
    Route::get('/', [$controller, 'show'])->name('show')->block();
    Route::post('/', [$controller, 'update'])->name('update')->block();
    Route::post('/phone', [$controller, 'send'])->name('phone.send')->block();
    Route::post('/phone/verify', [$controller, 'verify'])->name('phone.verify')->block();
});
