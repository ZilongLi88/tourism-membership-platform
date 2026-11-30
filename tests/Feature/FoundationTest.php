<?php

use App\Models\AuthAccount;
use Inertia\Testing\AssertableInertia as Assert;

it('serves the starter without a database schema', function () {
    config(['session.driver' => 'database', 'cache.default' => 'database']);
    $this->withoutVite()->get('/')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('welcome'));
});

it('provides the framework health endpoint', function () {
    $this->get('/up')->assertOk();
});

it('uses the separate account provider without enabling incomplete auth flows', function () {
    expect(config('auth.providers.auth_accounts.model'))->toBe(AuthAccount::class);
    expect(config('auth.guards.web.driver'))->toBe('session');
    $this->withoutVite()->get('/login')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Auth/customer-login'));
    // A3 exists but remains disabled without explicit local/test delivery configuration.
    config(['registration.enabled' => false]);
    $this->postJson('/register')->assertServiceUnavailable();
    $this->get('/forgot-password')->assertNotFound();
});

it('hides credentials and prevents mass assignment of account ownership', function () {
    $account = new AuthAccount;
    $account->setRawAttributes(['password' => 'secret', 'remember_token' => 'secret']);
    expect($account->toArray())->not->toHaveKeys(['password', 'remember_token']);
    expect($account->isFillable('operator_id'))->toBeFalse();
    expect($account->getTable())->toBe('auth_accounts');
});
