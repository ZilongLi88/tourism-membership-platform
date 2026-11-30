<?php

use App\Support\Application\Authentication\OperatorLoginLimiter;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation as Foundation;
use Tests\Support\EnforcedFoundationCsrf;

uses()->group('a1-phase-a');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Authentication tests require the isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    $this->withoutVite();
    config(['operator-login.identifier_attempts' => 5, 'operator-login.ip_attempts' => 30, 'operator-login.decay_seconds' => 60]);
    $this->account = Foundation::account('operator', ['email' => 'admin@example.test', 'password' => Hash::make(' exact-password ')]);
});

it('renders only the Operator login contract without secrets or operation keys', function () {
    $this->get('/admin/login')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Auth/operator-login')->where('auth.authenticated', false)
        ->missing('operation_key')->missing('password')->missing('account'));
    expect(Route::has('admin.login'))->toBeTrue()->and(Route::has('auth.operator.login.store'))->toBeTrue()
        ->and(Route::has('admin.home'))->toBeTrue()->and(Route::has('admin.logout'))->toBeTrue();
});

it('logs in the canonical Operator through the existing primitives and regenerates the session', function () {
    $this->get('/admin/login');
    $before = session()->getId();
    $token = session()->token();
    $this->post('/admin/login', ['email' => ' ADMIN@Example.TEST ', 'password' => ' exact-password '])->assertStatus(303)->assertRedirect('/admin');
    Auth::forgetGuards(); // Rehydrate from the established session, not the login call's cached user.
    $this->assertAuthenticatedAs($this->account, 'web');
    expect(session()->getId())->not->toBe($before)->and(session()->token())->not->toBe($token)
        ->and(session()->has('password_hash_web'))->toBeTrue()
        ->and(app(PrincipalResolver::class)->require(request())->type)->toBe(PrincipalType::Operator)
        ->and(Auth::user()->customer_id)->toBeNull();
});

it('refuses unavailable credential and account cases with the identical safe public outcome', function (string $case) {
    $email = 'admin@example.test';
    $password = ' exact-password ';
    match ($case) {
        'unknown' => $email = 'unknown@example.test',
        'wrong' => $password = 'wrong-canary-secret',
        'customer' => $email = Foundation::account('customer', ['email' => 'customer@example.test', 'password' => Hash::make($password)])->email,
        'disabled' => DB::table('auth_accounts')->where('id', $this->account->id)->update(['disabled_at' => now()]),
        'unverified' => DB::table('auth_accounts')->where('id', $this->account->id)->update(['email_verified_at' => null]),
        'role' => DB::table('operators')->where('id', $this->account->operator_id)->update(['role_reference' => 'Guide']),
    };
    $this->get('/admin/login');
    $this->post('/admin/login', compact('email', 'password'))->assertStatus(303)->assertRedirect('/admin/login')
        ->assertSessionHasErrors(['_form' => '无法登录，请检查登录信息。'])
        ->assertSessionHas('application_error.code', 'invalid_credentials')->assertSessionMissing('_old_input.password');
    $this->assertGuest('web');
    $this->get('/admin/login')->assertDontSee($password)->assertDontSee($this->account->id)
        ->assertInertia(fn (Assert $page) => $page->where('applicationError.message', '无法登录，请检查登录信息。'));
})->with(['unknown', 'wrong', 'customer', 'disabled', 'unverified', 'role']);

it('does not trim password or rewrite email provider characters', function (string $email, string $password) {
    $this->postJson('/admin/login', compact('email', 'password'))->assertUnprocessable()->assertJsonPath('error.code', 'invalid_credentials');
    $this->assertGuest();
})->with([['admin@example.test', 'exact-password'], ['admin+tag@example.test', ' exact-password '], ['a.dmin@example.test', ' exact-password ']]);

it('validates transport without disclosing accounts', function (array $input, string $field) {
    $this->postJson('/admin/login', $input)->assertUnprocessable()->assertJsonValidationErrors($field)->assertJsonPath('error.code', 'validation_failed');
    $this->assertGuest();
})->with([
    [['email' => 'not-an-email', 'password' => 'secret'], 'email'],
    [['email' => ['admin@example.test'], 'password' => 'secret'], 'email'],
    [['email' => 'admin@example.test'], 'password'],
    [['email' => 'admin@example.test', 'password' => []], 'password'],
]);

it('rejects all request identity and unsupported authority claims', function (string $field) {
    $this->postJson('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password ', $field => 'forged'])
        ->assertUnprocessable()->assertJsonValidationErrors('_form');
    $this->assertGuest();
})->with(['actor_id', 'owner_id', 'operator_id', 'customer_id', 'account_type', 'owner_type', 'role', 'remember', 'operation_key', 'redirect']);

it('preserves a Customer session on login GET and POST', function () {
    $customer = Foundation::account();
    $this->actingAs($customer)->get('/admin/login')->assertForbidden();
    $this->post('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password '])->assertForbidden();
    $this->assertAuthenticatedAs($customer);
});

it('redirects a current eligible Operator without switching credentials', function () {
    $this->actingAs($this->account)->get('/admin/login')->assertRedirect('/admin');
    $this->post('/admin/login', ['email' => 'other@example.test', 'password' => 'wrong'])->assertRedirect('/admin');
    $this->assertAuthenticatedAs($this->account);
});

it('refuses an existing ineligible Operator session without redirect loops', function (string $case) {
    if ($case === 'role') {
        DB::table('operators')->where('id', $this->account->operator_id)->update(['role_reference' => 'Guide']);
    } else {
        DB::table('auth_accounts')->where('id', $this->account->id)->update(['email_verified_at' => null]);
    }
    $this->actingAs($this->account)->get('/admin/login')->assertForbidden()->assertHeaderMissing('Location');
})->with(['role', 'unverified']);

it('applies private canonical identifier plus IP limits and resets only the successful identifier', function () {
    config(['operator-login.identifier_attempts' => 2]);
    $this->postJson('/admin/login', ['email' => ' ADMIN@example.test ', 'password' => 'wrong'])->assertUnprocessable();
    $keys = app(OperatorLoginLimiter::class)->keys(request());
    expect(implode(' ', $keys))->not->toContain('admin@example.test', '127.0.0.1', 'wrong');
    expect(RateLimiter::attempts($keys['identifier']))->toBe(1);
    $this->post('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password '])->assertRedirect('/admin');
    expect(RateLimiter::attempts($keys['identifier']))->toBe(0)->and(RateLimiter::attempts($keys['ip']))->toBe(2);
});

it('throttles normalized identifiers across session changes and recovers after configured expiry', function () {
    config(['operator-login.identifier_attempts' => 1, 'operator-login.decay_seconds' => 10]);
    $this->postJson('/admin/login', ['email' => ' UNKNOWN@example.test ', 'password' => 'wrong'])->assertUnprocessable();
    session()->migrate(true);
    $this->postJson('/admin/login', ['email' => 'unknown@example.test', 'password' => 'wrong'])->assertStatus(429)
        ->assertHeader('Retry-After')->assertJsonPath('error.code', 'too_many_requests')->assertDontSee('unknown@example.test');
    $this->travel(11)->seconds();
    $this->postJson('/admin/login', ['email' => 'unknown@example.test', 'password' => 'wrong'])->assertUnprocessable();
});

it('limits IP attempts across different identifiers without clearing them on successful login', function () {
    config(['operator-login.ip_attempts' => 1]);
    $this->postJson('/admin/login', ['email' => 'one@example.test', 'password' => 'wrong'])->assertUnprocessable();
    $this->postJson('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password '])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    $this->assertGuest();
});

it('separates identifier buckets for distinct IPs', function () {
    config(['operator-login.identifier_attempts' => 1]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/admin/login', ['email' => 'unknown@example.test', 'password' => 'wrong'])->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->postJson('/admin/login', ['email' => 'unknown@example.test', 'password' => 'wrong'])->assertUnprocessable();
});

it('accepts only approved Admin intended destinations through the existing validator', function (string $intended, string $expected) {
    // Isolate the allowlisted target shape from the production Admin home rendering.
    Route::middleware(['web', 'portal:admin'])->get('/admin/_intended', fn () => response()->noContent())->name('admin.home');
    Route::getRoutes()->refreshNameLookups();
    $this->withSession(['url.intended' => $intended])->post('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password '])
        ->assertRedirect($expected)->assertSessionMissing('url.intended');
})->with([
    ['/admin/_intended', '/admin/_intended'], ['/admin/_intended?secret=omit', '/admin/_intended'],
    ['https://evil.test/', '/admin'], ['//evil.test/', '/admin'], ['/member', '/admin'],
    ['/admin/../member', '/admin'], ['/admin/%2e%2e/member', '/admin'], ['/admin/missing', '/admin'], ['/admin/login', '/admin'],
]);

it('preserves real CSRF protection on login without requiring operation keys', function () {
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password '])->assertStatus(419);
    $this->withSession(['_token' => 'test-csrf'])->post('/admin/login', ['_token' => 'test-csrf', 'email' => 'admin@example.test', 'password' => ' exact-password '])->assertRedirect('/admin');
});

it('keeps password and account evidence out of logged failure context', function () {
    Log::spy();
    $this->postJson('/admin/login', ['email' => 'unknown@example.test', 'password' => 'credential-canary'])->assertUnprocessable()->assertDontSee('credential-canary');
    Log::shouldHaveReceived('log')->withArgs(fn ($level, $message, $context) => ! str_contains(json_encode([$message, $context]), 'credential-canary')
        && ! str_contains(json_encode($context), 'unknown@example.test'))->once();
});

it('routes unexpected session establishment failures through centralized redaction without authenticating', function () {
    Event::listen(Login::class, fn () => throw new RuntimeException('provider-canary-secret'));
    $this->postJson('/admin/login', ['email' => 'admin@example.test', 'password' => ' exact-password '])
        ->assertStatus(500)->assertJsonPath('error.code', 'internal_error')->assertDontSee('provider-canary-secret')->assertDontSee('exact-password');
    $this->assertGuest();
});
