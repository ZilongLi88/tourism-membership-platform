<?php

use App\Support\Application\PrincipalResolver;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation as Foundation;
use Tests\Support\EnforcedFoundationCsrf;

uses()->group('a1-phase-b');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Authentication tests require the isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    $this->withoutVite();
    $this->account = Foundation::account('operator', ['email' => 'admin@example.test', 'password' => Hash::make('test-password')]);
    // Test-only Member boundary; no Customer application route is introduced.
    Route::middleware(['web', 'portal:member'])->get('/member/_a1_probe', fn () => response('protected-member-canary'));
});

it('requires authentication before rendering Admin home and stores only the safe intended path', function () {
    $this->get('/admin?private=canary')->assertRedirect('/admin/login')->assertSessionHas('url.intended', '/admin')->assertDontSee('运营管理首页');
});

it('renders Admin home with only the approved shaped principal and no business data', function () {
    $this->actingAs($this->account)->get('/admin')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/home')->where('auth', ['authenticated' => true, 'principal' => ['type' => 'operator', 'portal' => 'admin']])
        ->missing('operator')->missing('account')->missing('customers')->missing('bookings')->missing('notifications')->missing('operation_key'))
        ->assertDontSee($this->account->id)->assertDontSee($this->account->operator_id)->assertDontSee($this->account->password);
});

it('preserves Customer identity across every Operator entry boundary', function (string $path, string $method) {
    $customer = Foundation::account();
    $this->actingAs($customer)->{$method}($path)->assertForbidden()->assertDontSee('Admin/home')->assertDontSee('运营管理首页')->assertHeaderMissing('Location');
    $this->assertAuthenticatedAs($customer);
})->with([['/admin', 'get'], ['/admin/login', 'get'], ['/admin/logout', 'post']]);

it('refuses Operator access to the Member boundary without exposing its data', function () {
    $this->actingAs($this->account)->get('/member/_a1_probe')->assertForbidden()->assertDontSee('protected-member-canary')->assertHeaderMissing('Location');
    $this->assertAuthenticatedAs($this->account);
});

it('retains verified and Admin capability checks on home', function (string $case) {
    if ($case === 'role') {
        DB::table('operators')->where('id', $this->account->operator_id)->update(['role_reference' => 'Guide']);
    } else {
        DB::table('auth_accounts')->where('id', $this->account->id)->update(['email_verified_at' => null]);
    }
    $this->actingAs($this->account)->get('/admin')->assertForbidden()->assertDontSee('Admin/home');
    // Capability/verification loss must not trap an Operator in a session.
    $this->post('/admin/logout')->assertRedirect('/admin/login');
    $this->assertGuest();
})->with(['role', 'unverified']);

it('completes the login home logout lifecycle without operation keys', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->get('/admin/login')->assertOk();
    $this->post('/admin/login', ['email' => ' ADMIN@example.test ', 'password' => 'test-password'])->assertRedirect('/admin');
    Auth::forgetGuards();
    $this->get('/admin')->assertOk();
    $this->get('/admin/login')->assertRedirect('/admin');
    $sessionId = session()->getId();
    $csrf = session()->token();
    session()->put('application.operation_intents.canary', 'bound-intent');
    Event::fake([Logout::class]);
    $this->post('/admin/logout')->assertStatus(303)->assertRedirect('/admin/login')
        ->assertSessionMissing('application.operation_intents')->assertSessionMissing('url.intended')->assertSessionMissing('password_hash_web');
    expect(session()->getId())->not->toBe($sessionId)->and(session()->token())->not->toBe($csrf);
    $this->assertGuest();
    expect(app(PrincipalResolver::class)->resolve(request()))->toBeNull();
    Event::assertDispatched(Logout::class, fn ($event) => $event->guard === 'web' && $event->user->id === $this->account->id);
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('deletes the database-backed authenticated session and refuses a replayed old cookie', function () {
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $this->get('/admin/login');
    $login = $this->post('/admin/login', ['email' => 'admin@example.test', 'password' => 'test-password'])->assertRedirect('/admin');
    $cookieName = config('session.cookie');
    $oldCookie = $login->getCookie($cookieName)->getValue();
    expect(DB::table('sessions')->where('id', $oldCookie)->where('user_id', $this->account->id)->exists())->toBeTrue();
    $this->withCookie($cookieName, $oldCookie)->post('/admin/logout')->assertRedirect('/admin/login');
    expect(DB::table('sessions')->where('id', $oldCookie)->exists())->toBeFalse();
    Auth::forgetGuards();
    $this->withCookie($cookieName, $oldCookie)->get('/admin')->assertRedirect('/admin/login')->assertDontSee('Admin/home');
    $this->assertGuest();
});

it('keeps logout POST-only and enforces normal CSRF', function () {
    $this->actingAs($this->account)->get('/admin/logout')->assertStatus(405);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/admin/logout')->assertStatus(419);
    $this->assertAuthenticatedAs($this->account);
    $this->withSession(['_token' => 'logout-csrf'])->post('/admin/logout', ['_token' => 'logout-csrf'])->assertRedirect('/admin/login');
    $this->assertGuest();
});

it('handles guest repeats safely and ignores unsafe logout destinations', function () {
    $this->withSession(['url.intended' => 'https://evil.test/'])->post('/admin/logout', ['redirect' => 'https://evil.test/'])->assertStatus(303)->assertRedirect('/admin/login')->assertSessionMissing('url.intended');
    $this->post('/admin/logout')->assertRedirect('/admin/login');
    $this->assertGuest();
});

it('uses only the current Operator session regardless of supplied account and actor IDs', function () {
    $other = Foundation::account('operator');
    $this->actingAs($this->account)->post('/admin/logout', ['account_id' => $other->id, 'owner_id' => $other->operator_id, 'actor_id' => $other->operator_id, 'role' => 'Admin'])
        ->assertRedirect('/admin/login');
    $this->assertGuest();
    expect($other->fresh()->disabled_at)->toBeNull()->and($other->fresh()->operator_id)->toBe($other->operator_id);
});

it('does not reset independent login limiter history during logout', function () {
    RateLimiter::hit('operator-login:ip:preserve', 60);
    $this->actingAs($this->account)->post('/admin/logout')->assertRedirect('/admin/login');
    expect(RateLimiter::attempts('operator-login:ip:preserve'))->toBe(1);
});

it('rechecks disabled accounts before Admin data and clears their session', function () {
    $this->actingAs($this->account);
    DB::table('auth_accounts')->where('id', $this->account->id)->update(['disabled_at' => now()]);
    $this->get('/admin')->assertRedirect('/admin/login')->assertDontSee('Admin/home');
    $this->assertGuest();
});

it('rejects password-session evidence after a credential change', function () {
    $this->post('/admin/login', ['email' => 'admin@example.test', 'password' => 'test-password'])->assertRedirect('/admin');
    DB::table('auth_accounts')->where('id', $this->account->id)->update(['password' => Hash::make('changed-password')]);
    Auth::forgetGuards();
    $this->get('/admin')->assertRedirect('/admin/login')->assertDontSee('Admin/home');
    $this->assertGuest();
});

it('invalidates session state even when a logout event listener fails and redacts the error', function () {
    $this->actingAs($this->account);
    Event::listen(Logout::class, fn () => throw new RuntimeException('logout-secret-canary'));
    $this->postJson('/admin/logout')->assertStatus(500)->assertJsonPath('error.code', 'internal_error')->assertDontSee('logout-secret-canary');
    $this->assertGuest();
    expect(app(PrincipalResolver::class)->resolve(request()))->toBeNull();
});
