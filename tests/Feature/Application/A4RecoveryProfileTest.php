<?php

use App\Models\AuthAccount;
use App\Support\Application\Recovery\FakeRecoverySms;
use App\Support\Authentication\ProofSecrets;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;

uses()->group('a4');
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1', 'recovery.enabled' => true, 'recovery.delivery' => 'fake']);
    app(Kernel::class);
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
});
function a4Token(bool $phone = false): array
{
    return ['continuation' => session(($phone ? 'phone_flow' : 'recovery_flow').'.token')];
}
function a4Start($test): void
{
    $test->get('/recovery')->assertOk();
    $test->post('/recovery/identity', ['name' => 'Jane Smith', 'date_of_birth' => '1990-02-03'])->assertRedirect('/recovery');
}
function a4Grant($test): void
{
    a4Start($test);
    $test->post('/recovery/send', a4Token())->assertRedirect('/recovery');
    $test->postJson('/recovery/verify', a4Token() + ['code' => app(FakeRecoverySms::class)->captured('+64211234567')])->assertRedirect('/recovery');
}
function a4ProfileKey($test): string
{
    $key = '';
    $test->get('/member/profile')->assertInertia(function (Assert $page) use (&$key) {
        $page->component('Member/profile')->where('operation_key', function ($value) use (&$key) {
            $key = $value;

            return is_string($value);
        });
    });

    return $key;
}

it('renders a minimal guest recovery form with no account authority', function () {
    $this->get('/recovery')->assertInertia(fn (Assert $p) => $p->component('Auth/recovery')->where('stage', 'identity')->missing('customer_id')->missing('phone'));
});
it('resolves only exact normalized name and ISO DOB', function (array $input, bool $selected) {
    Customers::account();
    $this->get('/recovery');
    $this->post('/recovery/identity', $input)->assertRedirect('/recovery');
    expect(session('recovery_flow.account') !== null)->toBe($selected);
})->with([
    [['name' => ' Jane Smith ', 'date_of_birth' => '1990-02-03'], true],
    [['name' => 'jane smith', 'date_of_birth' => '1990-02-03'], false],
    [['name' => 'Jane Smith', 'date_of_birth' => '1990-02-04'], false],
]);
it('rejects malformed dates and client target selection', function (array $input) {
    $this->postJson('/recovery/identity', $input)->assertUnprocessable();
})->with([
    [['name' => 'Jane', 'date_of_birth' => '1990-02-30']],
    [['name' => 'Jane', 'date_of_birth' => '1990-02-03', 'customer_id' => 'arbitrary']],
]);
it('uses exact phone only to disambiguate and never reveals candidates', function () {
    $one = Customers::account();
    Customers::account(['phone' => '+64221234567']);
    a4Start($this);
    expect(session('recovery_flow.account'))->toBeNull();
    $this->get('/recovery')->assertInertia(fn (Assert $p) => $p->where('stage', 'disambiguate')->missing('candidates')->missing('count'));
    $this->post('/recovery/disambiguate', a4Token() + ['phone' => '0211234567'])->assertRedirect('/recovery');
    expect(session('recovery_flow.account'))->toBe($one->id);
});
it('stops at help when exact name DOB and shared phone remain ambiguous', function () {
    Customers::account();
    Customers::account();
    a4Start($this);
    $this->post('/recovery/disambiguate', a4Token() + ['phone' => '0211234567'])->assertRedirect('/recovery');
    expect(session('recovery_flow.stage'))->toBe('help')->and(DB::table('phone_otp_challenges')->count())->toBe(0);
});
it('keeps unknown disabled and incomplete selections publicly indistinguishable', function (string $kind) {
    if ($kind !== 'unknown') {
        Customers::account($kind === 'unverified' ? ['phone_verified_at' => null] : ($kind === 'no-phone' ? ['phone' => null, 'phone_verified_at' => null] : []), $kind === 'disabled' ? ['disabled_at' => now()] : []);
    }
    a4Start($this);
    $this->get('/recovery')->assertInertia(fn (Assert $p) => $p->where('stage', 'otp')->missing('account')->missing('phone'));
    $this->post('/recovery/send', a4Token())->assertRedirect('/recovery');
    expect(DB::table('phone_otp_challenges')->count())->toBe(0);
    $this->postJson('/recovery/verify', a4Token() + ['code' => '00000000'])->assertConflict()->assertJsonPath('error.code', 'verification_failed');
    $this->post('/recovery/help')->assertRedirect('/recovery');
    expect(session('recovery_flow.stage'))->toBe('help');
})->with(['unknown', 'disabled', 'unverified', 'no-phone']);
it('requires session-bound continuation', function () {
    Customers::account();
    a4Start($this);
    $this->postJson('/recovery/send', ['continuation' => 'forged'])->assertConflict();
    session()->put('recovery_flow.session', str_repeat('f', 64));
    session()->save();
    $this->postJson('/recovery/send', a4Token())->assertConflict();
});
it('enforces cooldown supersession and persistent attempts', function () {
    Customers::account();
    a4Start($this);
    $this->post('/recovery/send', a4Token())->assertRedirect('/recovery');
    $old = session('recovery_flow.challenge');
    $this->postJson('/recovery/send', a4Token())->assertStatus(429);
    $this->postJson('/recovery/verify', a4Token() + ['code' => 'not-code'])->assertUnprocessable();
    $code = app(FakeRecoverySms::class)->captured('+64211234567');
    $wrong = $code === '00000000' ? '11111111' : '00000000';
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/recovery/verify', a4Token() + ['code' => $wrong])->assertConflict();
    }
    $this->postJson('/recovery/verify', a4Token() + ['code' => $code])->assertConflict();
    expect(DB::table('phone_otp_challenges')->value('attempt_count'))->toBe(5);
    Cache::flush();
    $this->post('/recovery/send', a4Token())->assertRedirect('/recovery');
    expect(DB::table('phone_otp_challenges')->where('id', $old)->value('invalidated_at'))->not->toBeNull();
});
it('rejects expired OTP', function () {
    config(['recovery.otp_seconds' => 1]);
    Customers::account();
    a4Start($this);
    $this->post('/recovery/send', a4Token());
    sleep(2);
    $this->postJson('/recovery/verify', a4Token() + ['code' => app(FakeRecoverySms::class)->captured('+64211234567')])->assertConflict();
});
it('creates an audited opaque grant and prevents OTP reuse', function () {
    $account = Customers::account();
    a4Grant($this);
    $grant = DB::table('customer_password_reset_grants')->first();
    expect($grant->auth_account_id)->toBe($account->id)->and($grant->source)->toBe('phone_otp')->and($grant->token_digest)->toBe(hash('sha256', Crypt::decryptString(session('recovery_flow.secret'))));
    $this->get('/recovery')->assertInertia(fn (Assert $p) => $p->where('stage', 'reset')->missing('grant')->missing('secret')->missing('account'));
    $this->postJson('/recovery/verify', a4Token() + ['code' => app(FakeRecoverySms::class)->captured('+64211234567')])->assertConflict();
    expect(DB::table('customer_password_reset_grants')->count())->toBe(1);
});
it('resets only the resolved shared-phone account and revokes only its sessions', function () {
    $account = Customers::account();
    $other = Customers::account(['display_name' => 'Someone Else']);
    foreach ([$account, $other] as $a) {
        DB::table('sessions')->insert(['id' => 'session-'.$a->id, 'user_id' => $a->id, 'payload' => 'test', 'last_activity' => time()]);
    }
    a4Grant($this);
    $token = a4Token();
    $oldSession = session()->getId();
    $oldCsrf = session()->token();
    $this->post('/recovery/reset', $token + ['password' => 'new-password', 'password_confirmation' => 'new-password', 'auth_account_id' => $other->id])->assertRedirect('/login');
    expect(Hash::check('new-password', $account->fresh()->password))->toBeTrue()->and(Hash::check(' exact-password ', $account->fresh()->password))->toBeFalse()
        ->and($account->fresh()->remember_token)->not->toBeNull()->and(DB::table('sessions')->where('user_id', $account->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->id)->count())->toBe(1)->and(Hash::check(' exact-password ', $other->fresh()->password))->toBeTrue()
        ->and(session()->getId())->not->toBe($oldSession)->and(session()->token())->not->toBe($oldCsrf);
    $this->assertGuest();
    $this->get('/member')->assertRedirect('/login');
    $this->postJson('/recovery/reset', $token + ['password' => 'again-password', 'password_confirmation' => 'again-password'])->assertConflict();
});
it('rejects expired grants without changing credentials', function () {
    config(['recovery.grant_seconds' => 1]);
    $account = Customers::account();
    a4Grant($this);
    sleep(2);
    $this->postJson('/recovery/reset', a4Token() + ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertConflict();
    expect(Hash::check(' exact-password ', $account->fresh()->password))->toBeTrue();
});
it('bounds identity and send attempts with configurable limits', function () {
    config(['recovery.identity_attempts' => 1]);
    Customers::account();
    a4Start($this);
    $this->postJson('/recovery/identity', ['name' => 'Jane Smith', 'date_of_birth' => '1990-02-03'])->assertStatus(429);
});
it('never permits production or staging fake delivery', function (string $environment) {
    app()->detectEnvironment(fn () => $environment);
    $this->getJson('/recovery')->assertStatus(503);
    expect(fn () => app(FakeRecoverySms::class)->send('+64211234567', '12345678'))->toThrow(ServiceUnavailableHttpException::class);
})->with(['production', 'staging']);
it('protects profile and recovery from wrong portals without switching', function () {
    $operator = ApplicationFoundation::account('operator');
    $this->actingAs($operator);
    $this->getJson('/member/profile')->assertForbidden();
    $this->getJson('/recovery')->assertForbidden();
    $this->assertAuthenticatedAs($operator);
});
it('renders only the own profile fields', function () {
    $account = Customers::account();
    $this->actingAs($account);
    $this->get('/member/profile')->assertInertia(fn (Assert $p) => $p->component('Member/profile')->where('profile.name', 'Jane Smith')->where('profile.phone_verified', true)->missing('profile.id')->missing('profile.member_status')->missing('profile.password'));
    $this->get('/recovery')->assertRedirect('/member/profile');
});
it('updates and removes optional fields with replay protection', function (string $field) {
    $account = Customers::account();
    $this->actingAs($account);
    $key = a4ProfileKey($this);
    $value = $field === 'email' ? 'new@example.test' : 'Auckland';
    $this->post('/member/profile', ['operation_key' => $key, $field => $value])->assertRedirect('/member/profile');
    $count = DB::table('audit_logs')->count();
    $this->post('/member/profile', ['operation_key' => $key, $field => $value])->assertRedirect('/member/profile');
    expect(DB::table('audit_logs')->count())->toBe($count);
    $this->postJson('/member/profile', ['operation_key' => $key, $field => null])->assertConflict();
    $key = a4ProfileKey($this);
    $this->post('/member/profile', ['operation_key' => $key, $field => null])->assertRedirect('/member/profile');
    expect(DB::table('customers')->where('id', $account->customer_id)->value($field))->toBeNull();
})->with(['email', 'home_address']);
it('requires current password for sensitive changes and preserves identity', function (string $field, string $value) {
    $account = Customers::account();
    $this->actingAs($account);
    $key = a4ProfileKey($this);
    $id = $account->customer_id;
    $this->postJson('/member/profile', ['operation_key' => $key, $field => $value])->assertUnauthorized();
    $this->postJson('/member/profile', ['operation_key' => $key, $field => $value, 'current_password' => 'wrong'])->assertUnauthorized();
    $this->post('/member/profile', ['operation_key' => $key, $field => $value, 'current_password' => ' exact-password '])->assertRedirect('/member/profile');
    expect($account->fresh()->customer_id)->toBe($id)->and(DB::table('customers')->count())->toBe(1);
})->with([['name', 'Jane New'], ['date_of_birth', '1990-02-04'], ['phone', '0221234567']]);
it('stores replacement phone unverified then atomically verifies only the stored phone', function () {
    $account = Customers::account();
    $this->actingAs($account);
    $key = a4ProfileKey($this);
    $this->post('/member/profile', ['operation_key' => $key, 'phone' => '0221234567', 'current_password' => ' exact-password '])->assertRedirect('/member/profile');
    expect(DB::table('customers')->value('phone_verified_at'))->toBeNull();
    $this->post('/member/profile/phone')->assertRedirect('/member/profile');
    $this->postJson('/member/profile/phone/verify', a4Token(true) + ['code' => app(FakeRecoverySms::class)->captured('+64221234567')])->assertRedirect('/member/profile');
    expect(DB::table('customers')->value('phone_verified_at'))->not->toBeNull()->and(DB::table('phone_otp_challenges')->value('consumed_at'))->not->toBeNull();
    $this->postJson('/member/profile/phone/verify', a4Token(true) + ['code' => '12345678'])->assertConflict();
});
it('rejects stale replacement proof after another phone change', function () {
    $account = Customers::account(['phone_verified_at' => null]);
    $this->actingAs($account);
    $this->post('/member/profile/phone');
    $token = a4Token(true);
    $code = app(FakeRecoverySms::class)->captured('+64211234567');
    $key = a4ProfileKey($this);
    $this->post('/member/profile', ['operation_key' => $key, 'phone' => '0221234567', 'current_password' => ' exact-password '])->assertRedirect('/member/profile');
    $this->postJson('/member/profile/phone/verify', $token + ['code' => $code])->assertConflict();
    expect(DB::table('phone_otp_challenges')->value('invalidated_at'))->not->toBeNull()->and(DB::table('customers')->value('phone_verified_at'))->toBeNull();
});
it('does not expose secrets or allow business field mutation', function () {
    $account = Customers::account();
    $this->actingAs($account);
    $key = a4ProfileKey($this);
    $this->postJson('/member/profile', ['operation_key' => $key, 'member_status' => 'Active', 'password' => 'leak-me'])->assertUnprocessable()->assertDontSee('leak-me');
    expect(DB::table('customers')->value('member_status'))->toBe('Inactive');
});

it('rejects registration-purpose proof even with a server-side challenge substitution', function () {
    Customers::account();
    a4Start($this);
    $this->post('/recovery/send', a4Token());
    $original = DB::table('phone_otp_challenges')->first();
    $id = (string) Str::uuid();
    $code = '12345678';
    $secrets = app(ProofSecrets::class);
    DB::table('phone_otp_challenges')->insert(['id' => $id, 'purpose' => 'registration', 'intent_id' => (string) Str::uuid(),
        'phone_e164' => $original->phone_e164, 'context_digest' => $original->context_digest, 'session_binding_digest' => $original->session_binding_digest,
        'code_mac' => $secrets->mac($code, $id, 'registration', $original->phone_e164, $original->context_digest),
        'key_id' => 'test-v1', 'created_at' => now(), 'expires_at' => now()->addMinutes(5), 'attempt_limit' => 5]);
    DB::table('phone_otp_challenges')->where('id', $id)->update(['sent_at' => DB::raw('clock_timestamp()')]);
    session()->put('recovery_flow.challenge', $id);
    session()->save();
    $this->postJson('/recovery/verify', a4Token() + ['code' => $code])->assertConflict();
    expect(DB::table('customer_password_reset_grants')->count())->toBe(0);
});
it('rolls back grant consumption and password mutation on downstream failure', function () {
    $account = Customers::account();
    a4Grant($this);
    $once = true;
    AuthAccount::saving(function () use (&$once) {
        if ($once) {
            $once = false;
            throw new RuntimeException('secret-failure-canary');
        }
    });
    try {
        $payload = a4Token() + ['password' => 'new-password', 'password_confirmation' => 'new-password'];
        $this->postJson('/recovery/reset', $payload)->assertStatus(500)->assertDontSee('secret-failure-canary');
        expect(DB::table('customer_password_reset_grants')->value('consumed_at'))->toBeNull()->and(Hash::check(' exact-password ', $account->fresh()->password))->toBeTrue();
        $this->post('/recovery/reset', $payload)->assertRedirect('/login');
    } finally {
        AuthAccount::flushEventListeners();
    }
});
it('serializes competing proof workers using an independent database connection', function () {
    Customers::account();
    a4Grant($this);
    config(['database.connections.a4_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('a4_competitor');
    $other->selectOne("SELECT pg_advisory_lock(hashtextextended('a4-proof-coordinator-v1', 0))");
    $payload = a4Token() + ['password' => 'new-password', 'password_confirmation' => 'new-password'];
    try {
        $this->postJson('/recovery/reset', $payload)->assertStatus(503);
        expect(DB::table('customer_password_reset_grants')->value('consumed_at'))->toBeNull();
    } finally {
        $other->selectOne("SELECT pg_advisory_unlock(hashtextextended('a4-proof-coordinator-v1', 0))");
        DB::purge('a4_competitor');
    }
    $this->post('/recovery/reset', $payload)->assertRedirect('/login');
    expect(DB::table('audit_logs')->where('action', 'customer_password_reset')->count())->toBe(1);
});
it('rejects a grant after the account is disabled', function () {
    $account = Customers::account();
    a4Grant($this);
    DB::table('auth_accounts')->where('id', $account->id)->update(['disabled_at' => now()]);
    $this->postJson('/recovery/reset', a4Token() + ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertConflict();
    expect(DB::table('customer_password_reset_grants')->value('invalidated_at'))->not->toBeNull();
});
it('allows a sensitive same-operation retry after its own session regeneration', function () {
    $account = Customers::account();
    $this->actingAs($account);
    $key = a4ProfileKey($this);
    $old = session()->getId();
    $payload = ['operation_key' => $key, 'name' => 'Changed Name', 'current_password' => ' exact-password '];
    $response = $this->post('/member/profile', $payload)->assertRedirect('/member/profile');
    expect(session()->getId())->not->toBe($old);
    $count = DB::table('audit_logs')->count();
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue())->post('/member/profile', $payload)->assertRedirect('/member/profile');
    expect(DB::table('audit_logs')->count())->toBe($count);
});
it('rejects old authenticated session payload even if an in-flight worker restores it after reset', function () {
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $account = Customers::account();
    $this->get('/login');
    $login = $this->post('/login', Customers::input())->assertRedirect('/member');
    $oldCookie = $login->getCookie(config('session.cookie'))->getValue();
    $saved = DB::table('sessions')->where('id', $oldCookie)->first();
    expect($saved)->not->toBeNull();
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    a4Grant($this);
    $this->post('/recovery/reset', a4Token() + ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertRedirect('/login');
    expect(DB::table('sessions')->where('id', $oldCookie)->exists())->toBeFalse();
    DB::table('sessions')->insert((array) $saved);
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $this->withCookie(config('session.cookie'), $oldCookie)->get('/member/profile')->assertRedirect('/login')->assertDontSee('Member/profile');
    $this->assertGuest();
});
it('requires web CSRF for recovery and phone mutation', function () {
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/recovery/identity', ['name' => 'Jane Smith', 'date_of_birth' => '1990-02-03'])->assertStatus(419);
    $this->actingAs(Customers::account(['phone_verified_at' => null]));
    $this->post('/member/profile/phone')->assertStatus(419);
});
it('retains historical audit and business records on ordinary profile edits', function () {
    $account = Customers::account();
    $this->actingAs($account);
    $key = a4ProfileKey($this);
    $tables = ['bookings', 'booking_participants', 'travel_day_facts', 'membership_history', 'sun_transactions', 'payments', 'refunds', 'referral_relationships'];
    $before = [];
    foreach ($tables as $table) {
        $before[$table] = DB::table($table)->get()->toJson();
    }
    $this->post('/member/profile', ['operation_key' => $key, 'email' => 'first@example.test'])->assertRedirect('/member/profile');
    $audits = DB::table('audit_logs')->orderBy('id')->get()->keyBy('id');
    $key = a4ProfileKey($this);
    $this->post('/member/profile', ['operation_key' => $key, 'email' => null])->assertRedirect('/member/profile');
    foreach ($tables as $table) {
        expect(DB::table($table)->get()->toJson())->toBe($before[$table]);
    }
    foreach ($audits as $id => $row) {
        expect(DB::table('audit_logs')->where('id', $id)->first())->toEqual($row);
    }
});

it('rejects prehashed new passwords and publishes only allowlisted success status', function () {
    $account = Customers::account();
    a4Grant($this);
    $hash = Hash::make('new-password');
    $this->postJson('/recovery/reset', a4Token() + ['password' => $hash, 'password_confirmation' => $hash])->assertUnprocessable();
    expect(DB::table('customer_password_reset_grants')->value('consumed_at'))->toBeNull();
    $this->post('/recovery/reset', a4Token() + ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertRedirect('/login')->assertSessionHas('application_status', 'completed');
    expect(Hash::check('new-password', $account->fresh()->password))->toBeTrue();
});

it('can restart a help flow without carrying old authority or resetting rate budgets', function () {
    config(['recovery.identity_attempts' => 1]);
    Customers::account();
    a4Start($this);
    $oldToken = a4Token();
    $this->post('/recovery/help')->assertRedirect('/recovery');
    $this->post('/recovery/restart')->assertRedirect('/recovery')->assertSessionMissing('recovery_flow');
    $this->get('/recovery')->assertInertia(fn (Assert $p) => $p->where('stage', 'identity'));
    $this->postJson('/recovery/send', $oldToken)->assertConflict();
    $this->postJson('/recovery/identity', ['name' => 'Jane Smith', 'date_of_birth' => '1990-02-03'])->assertStatus(429);
});
