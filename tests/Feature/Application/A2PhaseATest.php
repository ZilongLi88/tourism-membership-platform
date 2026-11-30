<?php

use App\Support\Application\Authentication\CustomerLoginLimiter;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation as Foundation;
use Tests\Support\CustomerLoginFoundation as CustomerFixture;
use Tests\Support\EnforcedFoundationCsrf;

uses()->group('a2-phase-a');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Authentication tests require the isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    $this->withoutVite();
    $this->withCredentials();
    $this->withCookie(config('session.cookie'), str_repeat('a', 40));
    config(['customer-login.identifier_attempts' => 5, 'customer-login.ip_attempts' => 30, 'customer-login.decay_seconds' => 60, 'customer-login.flow_seconds' => 300]);
});

it('renders a guest login contract without phone candidates or operation authority', function () {
    $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/customer-login')
        ->where('continuation', null)->where('auth.authenticated', false)->missing('account')->missing('customers')->missing('operation_key'));
    expect(Route::has('login'))->toBeTrue()->and(Route::has('auth.customer.login.disambiguate'))->toBeTrue()
        ->and(Route::has('logout'))->toBeTrue()->and(Route::has('member.home'))->toBeTrue();
});

it('authenticates an Inactive enrolled Customer without email or operation keys and regenerates the session', function () {
    $account = CustomerFixture::account();
    $this->get('/login');
    $before = session()->getId();
    $csrf = session()->token();
    $this->post('/login', CustomerFixture::input())->assertStatus(303)->assertRedirect('/member');
    Auth::forgetGuards();
    $this->assertAuthenticatedAs($account, 'web');
    expect(session()->getId())->not->toBe($before)->and(session()->token())->not->toBe($csrf)
        ->and(app(PrincipalResolver::class)->require(request())->type)->toBe(PrincipalType::Customer)
        ->and(session()->has('password_hash_web'))->toBeTrue()->and(session()->has('customer_login_flow'))->toBeFalse();
});

it('preserves exact name normalization through real middleware', function (string $stored, string $submitted, bool $matches) {
    CustomerFixture::account(['display_name' => $stored]);
    $response = $this->postJson('/login', array_replace(CustomerFixture::input(), ['name' => $submitted]));
    if ($matches) {
        $response->assertRedirect('/member');
    } else {
        $response->assertUnprocessable()->assertJsonPath('error.code', 'invalid_credentials');
        $this->assertGuest();
    }
})->with([
    ['José Smith', "  Jose\u{0301} Smith  ", true],
    ['Jane Smith', "\tJane Smith\t", false], ['Jane Smith', "\u{00a0}Jane Smith\u{00a0}", false],
    ['Jane Smith', 'Jane  Smith', false], ['Jane Smith', 'jane Smith', false],
    ["\tJane Smith\t", " \tJane Smith\t ", true],
]);

it('leaves unrelated fields and forms under normal trimming while password remains exact', function () {
    Route::middleware('web')->post('/foundation-trim', fn (Request $request) => response()->json($request->only(['name', 'note', 'password'])));
    $this->postJson('/foundation-trim', ['name' => "\tName\t", 'note' => ' note ', 'password' => ' secret '])
        ->assertJson(['name' => 'Name', 'note' => 'note', 'password' => ' secret ']);
    CustomerFixture::account();
    $this->post('/login', array_replace(CustomerFixture::input(), ['date_of_birth' => ' 1990-02-03 ']))->assertRedirect('/member');
});

it('rejects malformed name DOB and password as transport errors', function (array $changes, string $field) {
    $this->postJson('/login', array_replace(CustomerFixture::input(), $changes))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['name' => ['Jane']], 'name'], [['name' => '   '], 'name'],
    [['date_of_birth' => '1990-02-30'], 'date_of_birth'], [['date_of_birth' => '03/02/1990'], 'date_of_birth'],
    [['date_of_birth' => '1990-02-03T00:00:00Z'], 'date_of_birth'], [['password' => null], 'password'],
]);

it('returns identical safe failures and neutral continuation for unavailable accounts', function (string $case) {
    $customer = [];
    $account = [];
    $input = CustomerFixture::input();
    match ($case) {
        'unknown' => $input['name'] = 'Unknown Person', 'wrong' => $input['password'] = 'wrong-canary',
        'dob' => $input['date_of_birth'] = '1990-02-04',
        'disabled' => $account['disabled_at'] = now(), 'missing-dob' => $customer['date_of_birth'] = null,
        'unverified' => $customer['phone_verified_at'] = null,
        'guest' => $customer = ['registered_at' => null, 'member_status' => null],
        'no-account', 'ambiguous' => null,
    };
    $owner = CustomerFixture::account($customer, $account);
    if ($case === 'no-account') {
        DB::table('auth_accounts')->where('id', $owner->id)->delete();
    }
    if ($case === 'ambiguous') {
        CustomerFixture::account();
    }
    $this->get('/login');
    Log::spy();
    $this->post('/login', $input)->assertStatus(303)->assertRedirect('/login')
        ->assertSessionHasErrors(['_form' => '无法登录，请检查登录信息。'])->assertSessionMissing('_old_input.password');
    $this->assertGuest();
    $flow = session('customer_login_flow');
    expect($flow)->toHaveKeys(['name', 'dob', 'token', 'session', 'expires', 'attempts'])
        ->and(json_encode($flow))->not->toContain($input['password'], $owner->id, $owner->customer_id);
    $this->get('/login')->assertDontSee($owner->id)->assertDontSee($input['password'])->assertInertia(fn (Assert $page) => $page
        ->where('continuation', $flow['token'])->missing('candidates')->missing('ambiguous')->where('name', config('app.name'))->missing('date_of_birth'));
    Log::shouldHaveReceived('log')->withArgs(fn ($level, $message, $context) => ! str_contains(json_encode($context), $input['password'])
        && ! str_contains(json_encode($context), $owner->id))->once();
})->with(['unknown', 'wrong', 'dob', 'disabled', 'missing-dob', 'unverified', 'guest', 'no-account', 'ambiguous']);

it('uses exact phone only within the bound name DOB set and authenticates one Customer', function () {
    $first = CustomerFixture::account();
    $second = CustomerFixture::account(['phone' => '+64217654321']);
    CustomerFixture::account(['display_name' => 'Other Person', 'phone' => '+64217654321']);
    $this->get('/login');
    $this->post('/login', CustomerFixture::input())->assertSessionHasErrors('_form');
    $token = session('customer_login_flow.token');
    $this->post('/login/disambiguate', ['continuation' => $token, 'phone' => '021 765 4321', 'password' => ' exact-password '])->assertRedirect('/member');
    $this->assertAuthenticatedAs($second);
    expect(Auth::id())->not->toBe($first->id);
    expect(DB::table('phone_otp_challenges')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
});

it('never probes passwords across ambiguous accounts and verifies only the selected account', function () {
    $first = CustomerFixture::account();
    $second = CustomerFixture::account(['phone' => '+64217654321']);
    $hasher = Hash::getFacadeRoot();
    $checks = [];
    Hash::shouldReceive('check')->andReturnUsing(function ($password, $hash) use (&$checks, $hasher) {
        $checks[] = $hash;

        return $hasher->check($password, $hash);
    });
    $this->postJson('/login', CustomerFixture::input())->assertUnprocessable();
    expect($checks)->toHaveCount(1)->not->toContain($first->password, $second->password);
    $this->post('/login/disambiguate', ['continuation' => session('customer_login_flow.token'), 'phone' => '+64217654321', 'password' => ' exact-password '])->assertRedirect('/member');
    expect($checks)->toHaveCount(2)->and($checks[1])->toBe($second->password);
});

it('refuses zero or still ambiguous phone matches without guessing or OTP', function (string $phone) {
    CustomerFixture::account();
    CustomerFixture::account();
    $this->postJson('/login', CustomerFixture::input())->assertUnprocessable();
    $this->postJson('/login/disambiguate', ['continuation' => session('customer_login_flow.token'), 'phone' => $phone, 'password' => ' exact-password '])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_credentials');
    $this->assertGuest();
    expect(DB::table('phone_otp_challenges')->count())->toBe(0);
})->with(['+64211234567', '+64217654321', 'bad-phone', '']);

it('rejects missing tampered expired cross-session and superseded continuations', function (string $case) {
    CustomerFixture::account();
    CustomerFixture::account(['phone' => '+64217654321']);
    $this->postJson('/login', CustomerFixture::input())->assertUnprocessable();
    $token = session('customer_login_flow.token');
    match ($case) {
        'missing' => $token = null, 'tampered' => $token = str_repeat('a', 64),
        'expired' => $this->travel(301)->seconds(), 'session' => $this->withCookie(config('session.cookie'), str_repeat('b', 40)),
        'superseded' => $this->postJson('/login', array_replace(CustomerFixture::input(), ['name' => 'Other']))->assertUnprocessable(),
    };
    $this->postJson('/login/disambiguate', ['continuation' => $token, 'phone' => '+64217654321', 'password' => ' exact-password '])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_credentials');
    $this->assertGuest();
})->with(['missing', 'tampered', 'expired', 'session', 'superseded']);

it('rejects request identity overrides in both steps', function (string $field) {
    $this->postJson('/login', CustomerFixture::input() + [$field => 'forged'])->assertJsonValidationErrors('_form');
    $this->postJson('/login/disambiguate', ['continuation' => 'forged', 'phone' => '+64211234567', 'password' => 'secret', $field => 'forged'])->assertJsonValidationErrors('_form');
})->with(['customer_id', 'owner_id', 'account_type', 'operator_id', 'role', 'operation_key']);

it('shares the composite throttle across initial continuation and regenerated attempts', function () {
    config(['customer-login.identifier_attempts' => 3]);
    CustomerFixture::account();
    CustomerFixture::account();
    $this->postJson('/login', CustomerFixture::input())->assertUnprocessable();
    $keys = app(CustomerLoginLimiter::class)->keys(request());
    expect(implode(' ', $keys))->not->toContain('Jane', '1990', '127.0.0.1');
    $this->postJson('/login/disambiguate', ['continuation' => 'bad', 'phone' => '+64217654321', 'password' => 'bad'])->assertUnprocessable();
    $this->postJson('/login', CustomerFixture::input())->assertUnprocessable();
    $this->postJson('/login/disambiguate', ['continuation' => session('customer_login_flow.token'), 'phone' => '+64211234567', 'password' => 'bad'])
        ->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error.code', 'too_many_requests');
    expect(RateLimiter::attempts($keys['identifier']))->toBe(3);
});

it('clears only the successful identifier after phone login', function () {
    CustomerFixture::account();
    CustomerFixture::account(['phone' => '+64217654321']);
    $this->postJson('/login', CustomerFixture::input())->assertUnprocessable();
    $keys = app(CustomerLoginLimiter::class)->keys(request());
    $this->post('/login/disambiguate', ['continuation' => session('customer_login_flow.token'), 'phone' => '+64217654321', 'password' => ' exact-password '])->assertRedirect('/member');
    expect(RateLimiter::attempts($keys['identifier']))->toBe(0)->and(RateLimiter::attempts($keys['ip']))->toBe(2);
});

it('bounds malformed and rotating queries by IP and preserves budget across sessions', function () {
    config(['customer-login.ip_attempts' => 2]);
    $this->postJson('/login', [])->assertUnprocessable();
    session()->migrate(true);
    $this->postJson('/login/disambiguate', ['continuation' => 'bad', 'password' => 'secret'])->assertUnprocessable();
    $this->postJson('/login', CustomerFixture::input())->assertStatus(429);
});

it('allows unique retry without making phone universally required', function () {
    $account = CustomerFixture::account();
    $this->postJson('/login', array_replace(CustomerFixture::input(), ['password' => 'wrong']))->assertUnprocessable();
    $this->post('/login/disambiguate', ['continuation' => session('customer_login_flow.token'), 'password' => ' exact-password '])->assertRedirect('/member');
    $this->assertAuthenticatedAs($account);
});

it('preserves existing session portal identity on login entry', function () {
    $customer = CustomerFixture::account();
    $this->actingAs($customer)->get('/login')->assertRedirect('/member');
    $this->post('/login', CustomerFixture::input())->assertRedirect('/member');
    $this->assertAuthenticatedAs($customer);
    $operator = Foundation::account('operator');
    $this->actingAs($operator)->get('/login')->assertForbidden();
    $this->post('/login', CustomerFixture::input())->assertForbidden();
    $this->post('/login/disambiguate', ['password' => 'secret'])->assertForbidden();
    $this->assertAuthenticatedAs($operator);
});

it('uses only safe allowlisted Member intended destinations', function (string $intended, string $expected) {
    CustomerFixture::account();
    Route::middleware(['web', 'portal:member'])->get('/member/_target', fn () => response()->noContent())->name('member.home');
    Route::getRoutes()->refreshNameLookups();
    $this->withSession(['url.intended' => $intended])->post('/login', CustomerFixture::input())->assertRedirect($expected)->assertSessionMissing('url.intended');
})->with([
    ['/member/_target', '/member/_target'], ['/member/_target?secret=omit', '/member/_target'],
    ['/admin', '/member'], ['https://evil.test', '/member'], ['//evil.test', '/member'],
    ['/member/../admin', '/member'], ['/member/%2e%2e/admin', '/member'], ['/member/missing', '/member'],
]);

it('preserves CSRF and cleans up failed session establishment', function () {
    CustomerFixture::account();
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/login', CustomerFixture::input())->assertStatus(419);
    Event::listen(Login::class, fn () => throw new RuntimeException('secret-session-canary'));
    $this->postJson('/login', CustomerFixture::input() + ['_token' => session()->token()])
        ->assertStatus(500)->assertDontSee('secret-session-canary');
    $this->assertGuest();
});
