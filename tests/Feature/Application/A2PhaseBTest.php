<?php

use App\Support\Application\Authentication\CustomerLoginLimiter;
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
use Tests\Support\CustomerLoginFoundation as CustomerFixture;
use Tests\Support\EnforcedFoundationCsrf;

uses()->group('a2-phase-b');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Authentication tests require the isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    $this->withoutVite();
    $this->account = CustomerFixture::account();
});

it('requires authentication before Member home and stores only a safe intended path', function () {
    $this->get('/member?private=canary')->assertRedirect('/login')->assertSessionHas('url.intended', '/member')->assertDontSee('Member/home');
});

it('preserves the approved principal boundary alongside the A5 own dashboard', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    $this->actingAs($this->account)->get('/member')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Member/home')->where('auth', ['authenticated' => true, 'principal' => ['type' => 'customer', 'portal' => 'member']])
        ->missing('customer')->missing('account')->missing('bookings')->missing('membership')->missing('notifications')->missing('operation_key'))
        ->assertDontSee($this->account->id)->assertDontSee($this->account->customer_id)->assertDontSee($this->account->password);
    // A5 adds authorized own summary reads; identity/credentials and raw histories remain private.
    expect(implode(' ', $queries))->not->toContain('membership_history', 'payments', 'vip_activities');
    foreach ($queries as $sql) {
        expect(strtolower(ltrim($sql)))->not->toStartWith('insert ', 'update ', 'delete ');
    }
});

it('preserves Operator identity across every Customer entry boundary', function (string $path, string $method) {
    $operator = Foundation::account('operator');
    $this->actingAs($operator)->{$method}($path)->assertForbidden()->assertDontSee('Member/home')->assertHeaderMissing('Location');
    $this->assertAuthenticatedAs($operator);
    $this->get('/admin')->assertOk();
})->with([['/member', 'get'], ['/login', 'get'], ['/login', 'post'], ['/login/disambiguate', 'post'], ['/logout', 'post']]);

it('preserves Customer identity on Admin access and logout refusal', function () {
    $this->actingAs($this->account)->get('/admin')->assertForbidden()->assertDontSee('Admin/home');
    $this->post('/admin/logout')->assertForbidden();
    $this->get('/admin/login')->assertForbidden();
    $this->assertAuthenticatedAs($this->account);
    $this->get('/member')->assertOk();
});

it('completes unique and ambiguous session lifecycles without operation keys', function (bool $ambiguous) {
    $this->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->get('/member')->assertRedirect('/login');
    $this->get('/login')->assertOk();
    $before = session()->getId();
    if ($ambiguous) {
        $target = CustomerFixture::account(['phone' => '+64217654321']);
        $this->post('/login', CustomerFixture::input())->assertSessionHasErrors('_form');
        $this->post('/login/disambiguate', ['continuation' => session('customer_login_flow.token'), 'phone' => '021 765 4321', 'password' => ' exact-password '])->assertRedirect('/member');
    } else {
        $target = $this->account;
        $this->post('/login', CustomerFixture::input())->assertRedirect('/member');
    }
    $authenticatedId = session()->getId();
    expect($authenticatedId)->not->toBe($before);
    $this->withCookie(config('session.cookie'), $authenticatedId);
    Auth::forgetGuards();
    $this->assertAuthenticatedAs($target);
    $this->get('/member')->assertOk();
    $this->get('/admin')->assertForbidden();
    $this->get('/login')->assertRedirect('/member');
    $this->assertAuthenticatedAs($target);
    $csrf = session()->token();
    session()->put('customer_login_flow', ['token' => 'canary-continuation']);
    session()->put('application.operation_intents.canary', 'bound-intent');
    session()->save();
    Event::fake([Logout::class]);
    $this->post('/logout')->assertStatus(303)->assertRedirect('/login')->assertSessionMissing('customer_login_flow')
        ->assertSessionMissing('application.operation_intents')->assertSessionMissing('url.intended')->assertSessionMissing('password_hash_web');
    expect(session()->getId())->not->toBe($authenticatedId)->and(session()->token())->not->toBe($csrf);
    $this->assertGuest();
    expect(app(PrincipalResolver::class)->resolve(request()))->toBeNull();
    Event::assertDispatched(Logout::class, fn ($event) => $event->guard === 'web' && $event->user->id === $target->id);
    $this->get('/member')->assertRedirect('/login')->assertDontSee('Member/home');
})->with([false, true]);

it('deletes the persisted authenticated session and rejects replay of its old cookie', function () {
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $this->get('/login');
    $login = $this->post('/login', CustomerFixture::input())->assertRedirect('/member');
    $cookieName = config('session.cookie');
    $oldCookie = $login->getCookie($cookieName)->getValue();
    expect(DB::table('sessions')->where('id', $oldCookie)->where('user_id', $this->account->id)->exists())->toBeTrue();
    $this->withCookie($cookieName, $oldCookie)->post('/logout')->assertRedirect('/login');
    expect(DB::table('sessions')->where('id', $oldCookie)->exists())->toBeFalse();
    Auth::forgetGuards();
    $this->withCookie($cookieName, $oldCookie)->get('/member')->assertRedirect('/login')->assertDontSee('Member/home');
    $this->assertGuest();
});

it('requires POST and CSRF for logout while needing no operation key', function () {
    expect(Route::getRoutes()->getByName('logout')->gatherMiddleware())->toContain('web');
    $this->actingAs($this->account)->get('/logout')->assertStatus(405);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/logout')->assertStatus(419);
    $this->assertAuthenticatedAs($this->account);
    $this->withSession(['_token' => 'logout-csrf'])->post('/logout', ['_token' => 'logout-csrf'])->assertRedirect('/login');
    $this->assertGuest();
});

it('handles guest repeats safely and never follows supplied logout redirects', function () {
    $this->withSession(['url.intended' => 'https://evil.test/', 'customer_login_flow' => ['token' => 'secret-canary']])
        ->post('/logout', ['redirect' => '/admin'])->assertStatus(303)->assertRedirect('/login')
        ->assertSessionMissing('url.intended')->assertSessionMissing('customer_login_flow');
    $this->post('/logout')->assertRedirect('/login');
    $this->assertGuest();
});

it('ignores spoofed account selectors and logs out only the current session', function () {
    $other = CustomerFixture::account(['display_name' => 'Other Customer']);
    Event::fake([Logout::class]);
    $this->actingAs($this->account)->post('/logout', ['customer_id' => $other->customer_id, 'auth_account_id' => $other->id,
        'owner_id' => $other->customer_id, 'account_type' => 'operator', 'portal_type' => 'admin'])->assertRedirect('/login');
    $this->assertGuest();
    Event::assertDispatched(Logout::class, fn ($event) => $event->user->id === $this->account->id);
    expect($other->fresh()->disabled_at)->toBeNull()->and($other->fresh()->customer_id)->toBe($other->customer_id);
});

it('does not clear Customer or Operator limiter history on logout', function () {
    $this->postJson('/login', array_replace(CustomerFixture::input(), ['password' => 'wrong']))->assertUnprocessable();
    $keys = app(CustomerLoginLimiter::class)->keys(request());
    RateLimiter::hit('operator-login:ip:preserve', 60);
    $this->actingAs($this->account)->post('/logout')->assertRedirect('/login');
    foreach ($keys as $key) {
        expect(RateLimiter::attempts($key))->toBe(1);
    }
    expect(RateLimiter::attempts('operator-login:ip:preserve'))->toBe(1);
});

it('admits Inactive Customers without imposing VIP or new enrollment checks on home', function () {
    expect(DB::table('customers')->where('id', $this->account->customer_id)->value('member_status'))->toBe('Inactive');
    $this->post('/login', CustomerFixture::input())->assertRedirect('/member');
    $this->get('/member')->assertOk();
});

it('rejects a newly disabled account before protected data is exposed', function () {
    $this->actingAs($this->account);
    DB::table('auth_accounts')->where('id', $this->account->id)->update(['disabled_at' => now()]);
    $this->get('/member')->assertRedirect('/login')->assertDontSee('Member/home');
    $this->assertGuest();
});

it('rejects a changed password against the established session evidence', function () {
    $this->post('/login', CustomerFixture::input())->assertRedirect('/member');
    DB::table('auth_accounts')->where('id', $this->account->id)->update(['password' => Hash::make('changed-password')]);
    Auth::forgetGuards();
    $this->get('/member')->assertRedirect('/login')->assertDontSee('Member/home');
    $this->assertGuest();
});

it('invalidates the session even if a logout listener fails and redacts its message', function () {
    $this->actingAs($this->account);
    Event::listen(Logout::class, fn () => throw new RuntimeException('logout-secret-canary'));
    $this->postJson('/logout')->assertStatus(500)->assertJsonPath('error.code', 'internal_error')->assertDontSee('logout-secret-canary');
    $this->assertGuest();
    expect(app(PrincipalResolver::class)->resolve(request()))->toBeNull();
});
