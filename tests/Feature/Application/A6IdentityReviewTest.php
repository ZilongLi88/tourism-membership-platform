<?php

use App\Models\AuthAccount;
use App\Support\Application\Recovery\FakeRecoverySms;
use App\Support\Application\Registration\EnrollmentIdentity;
use App\Support\Application\Registration\FakeRegistrationSms;
use App\Support\Customers\RegistrationData;
use App\Support\Services\ApplicationError;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation as Portal;

uses()->group('a6-3');
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['session.driver' => 'database', 'admin-review.enabled' => true, 'authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1', 'registration.enabled' => true, 'registration.delivery' => 'fake', 'recovery.enabled' => true, 'recovery.delivery' => 'fake']);
    $this->withoutVite()->withCredentials();
    $this->admin = ApplicationFoundation::account('operator');
    $this->guest = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->guest, 'display_name' => 'Reviewed Guest']);
    a63Session($this, 'a', $this->admin);
});
afterEach(fn () => CarbonImmutable::setTestNow());
function a63Session($test, string $browser, ?AuthAccount $account = null): void
{
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $test->withCookie(config('session.cookie'), str_repeat($browser, 40));
    if ($account !== null) {
        $test->actingAs($account);
    }
}
function a63Page($test, string $path): array
{
    return $test->get($path)->assertOk()->viewData('page')['props'];
}
function a63Review($test, string $customer, string $kind, array $extra = []): array
{
    $page = a63Page($test, '/admin/customers/'.$customer.'/'.$kind);

    return $extra + ['operation_key' => $page['operation_key'], 'method' => 'Attended independent original-record review', 'evidence_reference' => 'controlled-fixture-001', 'reason' => 'Completed same-person verification', 'confirmed' => true];
}
function a63Details(): array
{
    return ['name' => 'Reviewed Guest', 'phone' => '0211234567', 'date_of_birth' => '1958-12-04', 'email' => null, 'home_address' => null];
}
function a63Guest($test): array
{
    $input = a63Review($test, $test->guest, 'enrollment', a63Details());
    $test->post('/admin/customers/'.$test->guest.'/enrollment', $input)->assertRedirect();
    $handoff = a63Page($test, '/admin/customers/'.$test->guest.'/enrollment')['issued']['handoff'];

    return [$input, $handoff];
}
function a63Pair($test): string
{
    a63Session($test, 'b');
    $test->post('/recovery/assisted')->assertRedirect('/recovery/assisted');
    $pair = a63Page($test, '/recovery/assisted')['pair'];
    a63Session($test, 'a', $test->admin);

    return $pair;
}
function a63Recovery($test, AuthAccount $account): array
{
    $pair = a63Pair($test);
    $input = a63Review($test, $account->customer_id, 'recovery', ['pairing_reference' => $pair]);
    $test->post('/admin/customers/'.$account->customer_id.'/recovery', $input)->assertRedirect();

    return [$pair, $input];
}
function a63Reset($test): array
{
    return ['continuation' => a63Page($test, '/recovery/assisted')['continuation'], 'password' => 'new-secure-password', 'password_confirmation' => 'new-secure-password'];
}
it('issues opaque v2 Guest authority with unchanged expiry and duplicate-free replay', function () {
    [$input,$handoff] = a63Guest($this);
    $row = DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->first();
    $result = json_decode($row->after_values)->result;
    expect($result->customer_id)->toBe($this->guest)->and(CarbonImmutable::parse($result->expires_at)->diffInSeconds(CarbonImmutable::parse($row->performed_at), true))->toBeLessThanOrEqual(1801);
    expect($handoff)->not->toContain($this->guest, 'Reviewed Guest', 'guest-enrollment-v1');
    $this->post('/admin/customers/'.$this->guest.'/enrollment', $input)->assertRedirect();
    expect(DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'guest-handoff.issued')->count())->toBe(1);
    $this->postJson('/admin/customers/'.$this->guest.'/enrollment', array_replace($input, ['reason' => 'Changed review']))->assertConflict();
});
it('consumes the issued Guest handoff through A3 preserving UUID and travel history', function () {
    $booking = Portal::booking($this->guest);
    Portal::travelDays($this->guest, 2);
    $history = DB::table('travel_day_facts')->get()->toJson();
    [$input,$handoff] = a63Guest($this);
    a63Session($this, 'b');
    $this->post('/register', a63Details() + ['handoff' => $handoff])->assertRedirect('/register');
    $continuation = ['continuation' => session('registration_flow.token')];
    $this->post('/register/otp', $continuation)->assertRedirect();
    $this->postJson('/register/otp/verify', $continuation + ['code' => app(FakeRegistrationSms::class)->captured('+64211234567')])->assertRedirect();
    $this->post('/register/complete', $continuation + ['operation_key' => session('registration_flow.operation'), 'password' => 'new-guest-password', 'password_confirmation' => 'new-guest-password'])->assertRedirect('/member');
    expect(Auth::user()->customer_id)->toBe($this->guest)->and(DB::table('customers')->where('id', $this->guest)->value('registered_at'))->not->toBeNull()->and(DB::table('travel_day_facts')->get()->toJson())->toBe($history)->and(DB::table('bookings')->where('id', $booking)->value('booker_customer_id'))->toBe($this->guest);
    a63Session($this, 'c');
    $this->postJson('/register', a63Details() + ['handoff' => $handoff])->assertConflict();
});
it('rejects Guest authority wrong purpose profile target substitution and expiry', function () {
    [$input,$handoff] = a63Guest($this);
    $payload = json_decode(Crypt::decryptString($handoff), true);
    $payload['purpose'] = 'password-reset';
    a63Session($this, 'b');
    $this->postJson('/register', a63Details() + ['handoff' => Crypt::encryptString(json_encode($payload))])->assertConflict();
    $this->postJson('/register', array_replace(a63Details(), ['name' => 'Different Person', 'handoff' => $handoff]))->assertConflict();
    $this->postJson('/register', a63Details() + ['handoff' => $handoff, 'customer_id' => (string) Str::uuid()])->assertStatus(422);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(31));
    expect(fn () => app(EnrollmentIdentity::class)->guest($handoff, new RegistrationData('Reviewed Guest', '0211234567', '1958-12-04')))->toThrow(ApplicationError::class);
});
it('refuses registered enrollment and unreviewed or arbitrary profile commands', function () {
    $account = Customers::account();
    $page = a63Page($this, '/admin/customers/'.$account->customer_id.'/enrollment');
    expect($page['eligible'])->toBeFalse()->and($page['operation_key'])->toBeNull();
    $input = a63Review($this, $this->guest, 'enrollment', a63Details());
    foreach ([['confirmed' => false], ['evidence_reference' => ''], ['customer_id' => $account->customer_id], ['password' => 'admin-selected-secret']] as $changes) {
        $this->postJson('/admin/customers/'.$this->guest.'/enrollment', array_replace($input, $changes))->assertStatus(422);
    }
    $this->postJson('/admin/customers/'.$account->customer_id.'/enrollment', $input)->assertStatus(422);
    $different = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $different, 'display_name' => 'Reviewed Guest', 'date_of_birth' => '1960-01-01']);
    $differentInput = a63Review($this, $different, 'enrollment', a63Details());
    $this->postJson('/admin/customers/'.$different.'/enrollment', $differentInput)->assertConflict();
    expect(DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->count())->toBe(0);
});
it('preserves raw reviewed name normalization without changing Guest identity prematurely', function () {
    $input = a63Review($this, $this->guest, 'enrollment', array_replace(a63Details(), ['name' => " \tE\u{0301}lodie\t "]));
    $this->post('/admin/customers/'.$this->guest.'/enrollment', $input)->assertRedirect();
    $row = DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->first();
    expect(json_decode($row->after_values)->result->profile->display_name)->toBe("\tÉlodie\t")->and(DB::table('customers')->where('id', $this->guest)->value('display_name'))->toBe('Reviewed Guest');
});
it('issues exact paired recovery without phone evidence and resets only that account via A4', function () {
    $account = Customers::account(['phone' => null, 'phone_verified_at' => null]);
    $other = Customers::account(['display_name' => 'Other']);
    $token = $account->remember_token;
    foreach ([$account, $other, $this->admin] as $i => $a) {
        DB::table('sessions')->insert(['id' => str_repeat((string) ($i + 1), 40), 'user_id' => $a->id, 'payload' => 'test', 'last_activity' => time()]);
    }
    [$pair,$input] = a63Recovery($this, $account);
    $grant = DB::table('customer_password_reset_grants')->first();
    expect($grant->customer_id)->toBe($account->customer_id)->and($grant->auth_account_id)->toBe($account->id)->and($grant->source)->toBe('admin_identity_review');
    $public = a63Page($this, '/admin/customers/'.$account->customer_id.'/recovery');
    expect($public['issued'])->toBe(['completed' => true]);
    a63Session($this, 'b');
    expect(a63Page($this, '/recovery/assisted')['stage'])->toBe('reset');
    $reset = a63Reset($this);
    $oldSession = session()->getId();
    $this->post('/recovery/assisted/reset', $reset)->assertRedirect('/login');
    $this->assertGuest();
    expect(Hash::check('new-secure-password', $account->fresh()->password))->toBeTrue()->and(Hash::check(' exact-password ', $account->fresh()->password))->toBeFalse()->and($account->fresh()->remember_token)->not->toBe($token)->and(session()->getId())->not->toBe($oldSession);
    expect(DB::table('sessions')->where('user_id', $account->id)->exists())->toBeFalse()->and(DB::table('sessions')->where('user_id', $other->id)->exists())->toBeTrue()->and(DB::table('sessions')->where('user_id', $this->admin->id)->exists())->toBeTrue();
    expect(DB::table('customers')->where('id', $account->customer_id)->value('phone_verified_at'))->toBeNull()->and(DB::table('customer_password_reset_grants')->where('id', $grant->id)->value('consumed_at'))->not->toBeNull();
    $this->postJson('/recovery/assisted/reset', $reset)->assertConflict();
});
it('replays issuance without duplicate grants or extended expiry and refuses pair reuse', function () {
    $account = Customers::account();
    [$pair,$input] = a63Recovery($this, $account);
    $grant = DB::table('customer_password_reset_grants')->first();
    $this->post('/admin/customers/'.$account->customer_id.'/recovery', $input)->assertRedirect();
    expect(DB::table('customer_password_reset_grants')->count())->toBe(1)->and(DB::table('customer_password_reset_grants')->first())->toEqual($grant)->and(DB::table('audit_logs')->where('action', 'password_reset_authorized')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'assisted-recovery.issued')->count())->toBe(1);
    $other = Customers::account(['display_name' => 'Other']);
    $new = a63Review($this, $other->customer_id, 'recovery', ['pairing_reference' => $pair]);
    $this->postJson('/admin/customers/'.$other->customer_id.'/recovery', $new)->assertConflict();
    $this->postJson('/admin/customers/'.$account->customer_id.'/recovery', array_replace($input, ['reason' => 'Different']))->assertConflict();
});
it('refuses foreign session forged continuation and supplied account grant or password authority', function () {
    $account = Customers::account();
    [$pair,$input] = a63Recovery($this, $account);
    $this->postJson('/admin/customers/'.$account->customer_id.'/recovery', $input + ['password' => 'admin-password'])->assertStatus(422);
    a63Session($this, 'b');
    $reset = a63Reset($this);
    $this->postJson('/recovery/assisted/reset', $reset + ['auth_account_id' => $this->admin->id])->assertStatus(422);
    $this->postJson('/recovery/assisted/reset', array_replace($reset, ['continuation' => str_repeat('f', 64)]))->assertConflict();
    a63Session($this, 'c');
    $this->postJson('/recovery/assisted/reset', $reset)->assertConflict();
    expect(Hash::check(' exact-password ', $account->fresh()->password))->toBeTrue();
});
it('expires pairing and issued recovery grants without extending retry authority', function () {
    config(['admin-review.pair_seconds' => 1]);
    $pair = a63Pair($this);
    sleep(2);
    $account = Customers::account();
    $input = a63Review($this, $account->customer_id, 'recovery', ['pairing_reference' => $pair]);
    $this->postJson('/admin/customers/'.$account->customer_id.'/recovery', $input)->assertConflict();
    config(['admin-review.pair_seconds' => 600, 'admin-review.grant_seconds' => 1]);
    [$pair,$input] = a63Recovery($this, $account);
    a63Session($this, 'b');
    $reset = a63Reset($this);
    sleep(2);
    $this->postJson('/recovery/assisted/reset', $reset)->assertConflict();
    expect(DB::table('customer_password_reset_grants')->count())->toBe(1);
});
it('refuses disabled or missing accounts and changed credential state', function () {
    $pair = a63Pair($this);
    $input = a63Review($this, $this->guest, 'recovery', ['pairing_reference' => $pair]);
    expect($input['operation_key'])->toBeNull();
    $account = Customers::account();
    [$pair,$input] = a63Recovery($this, $account);
    DB::table('auth_accounts')->where('id', $account->id)->update(['disabled_at' => now()]);
    a63Session($this, 'b');
    $this->postJson('/recovery/assisted/reset', a63Reset($this))->assertConflict();
});
it('requires verified Admin capability for every review and prevents session switching', function () {
    foreach (['enrollment', 'recovery'] as $kind) {
        DB::table('operators')->where('id', $this->admin->operator_id)->update(['role_reference' => 'Guide']);
        $this->get('/admin/customers/'.$this->guest.'/'.$kind)->assertForbidden();
        $this->postJson('/admin/customers/'.$this->guest.'/'.$kind, [])->assertForbidden();
    }
    $this->get('/recovery/assisted')->assertForbidden();
    a63Session($this, 'b', Customers::account());
    $this->get('/admin/customers/'.$this->guest.'/enrollment')->assertForbidden();
    $this->get('/recovery/assisted')->assertRedirect('/member/profile');
});
it('fails closed in production staging and when the local gate is disabled', function (string $env, bool $enabled) {
    config(['admin-review.enabled' => $enabled]);
    app()->instance('env', $env);
    $this->get('/admin/customers/'.$this->guest.'/enrollment')->assertStatus(503);
    a63Session($this, 'b');
    $this->get('/recovery/assisted')->assertStatus(503);
    $this->postJson('/recovery/assisted', ['_token' => session()->token()])->assertStatus(503);
})->with([['production', true], ['staging', true], ['testing', false]]);
it('rolls back recovery authority when issuance audit fails without exposing secrets', function () {
    $account = Customers::account();
    $pair = a63Pair($this);
    $input = a63Review($this, $account->customer_id, 'recovery', ['pairing_reference' => $pair]);
    DB::listen(function ($q) {
        if (str_starts_with($q->sql, 'insert into "audit_logs"') && in_array('assisted-recovery.issued', $q->bindings, true)) {
            throw new RuntimeException('secret-canary');
        }
    });
    $this->postJson('/admin/customers/'.$account->customer_id.'/recovery', $input)->assertStatus(500)->assertDontSee('secret-canary')->assertDontSee($pair);
    expect(DB::table('customer_password_reset_grants')->count())->toBe(0)->and(DB::table('audit_logs')->where('action', 'password_reset_authorized')->count())->toBe(0);
});
it('uses CSRF and rate bounds without operation keys on the Customer pairing step', function () {
    a63Session($this, 'b');
    config(['admin-review.request_attempts' => 1]);
    $this->post('/recovery/assisted')->assertRedirect();
    $this->postJson('/recovery/assisted')->assertStatus(429);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/recovery/assisted')->assertStatus(419);
    $this->post('/recovery/assisted/reset')->assertStatus(419);
    a63Session($this, 'a', $this->admin);
    $this->post('/admin/customers/'.$this->guest.'/enrollment')->assertStatus(419);
});
it('refuses wrong-purpose and cross-account grants even in corrupted coordinator state', function () {
    $a = Customers::account();
    [$pair,$input] = a63Recovery($this, $a);
    $grantA = DB::table('customer_password_reset_grants')->where('auth_account_id', $a->id)->value('id');
    a63Session($this, 'c');
    $this->post('/recovery/assisted')->assertRedirect();
    $pairC = a63Page($this, '/recovery/assisted')['pair'];
    a63Session($this, 'a', $this->admin);
    $b = Customers::account(['display_name' => 'Other']);
    $other = a63Review($this, $b->customer_id, 'recovery', ['pairing_reference' => $pairC]);
    $this->post('/admin/customers/'.$b->customer_id.'/recovery', $other)->assertRedirect();
    $key = 'a6-pair:'.hash_hmac('sha256', $pair, (string) config('authentication-proofs.key'));
    $record = json_decode(Crypt::decryptString(Cache::get($key)), true);
    $record['grant'] = DB::table('customer_password_reset_grants')->where('auth_account_id', $b->id)->value('id');
    Cache::put($key, Crypt::encryptString(json_encode($record)), 300);
    a63Session($this, 'b');
    $this->postJson('/recovery/assisted/reset', a63Reset($this))->assertConflict();
    expect(DB::table('customer_password_reset_grants')->where('id', $grantA)->value('consumed_at'))->toBeNull()->and(Hash::check(' exact-password ', $b->fresh()->password))->toBeTrue();
    // An OTP-only row cannot enter this path even with a forged server-side transport envelope.
    $record['grant'] = (string) Str::uuid();
    Cache::put($key, Crypt::encryptString(json_encode($record)), 300);
    $this->postJson('/recovery/assisted/reset', a63Reset($this))->assertConflict();
});
it('refuses normal A4 reset consumption of assisted authority and vice versa', function () {
    $account = Customers::account();
    [$pair,$input] = a63Recovery($this, $account);
    a63Session($this, 'b');
    $reset = a63Reset($this);
    $this->postJson('/recovery/reset', $reset)->assertConflict();
    $this->post('/recovery/identity', ['name' => 'Jane Smith', 'date_of_birth' => '1990-02-03'])->assertRedirect();
    $token = ['continuation' => session('recovery_flow.token')];
    $this->post('/recovery/send', $token)->assertRedirect();
    $this->postJson('/recovery/verify', $token + ['code' => app(FakeRecoverySms::class)->captured('+64211234567')])->assertRedirect();
    // Replacing the transport's grant with an OTP-source grant still fails the source check.
    $key = 'a6-pair:'.hash_hmac('sha256', $pair, (string) config('authentication-proofs.key'));
    $record = json_decode(Crypt::decryptString(Cache::get($key)), true);
    $record['grant'] = session('recovery_flow.grant');
    Cache::put($key, Crypt::encryptString(json_encode($record)), 300);
    $this->postJson('/recovery/assisted/reset', $reset)->assertConflict();
    expect(Hash::check(' exact-password ', $account->fresh()->password))->toBeTrue();
});
it('refuses completed-grant reissuance and never persists pairing or reset secrets in audit', function () {
    $account = Customers::account();
    [$pair,$input] = a63Recovery($this, $account);
    $grant = DB::table('customer_password_reset_grants')->first();
    $secret = hash_hmac('sha256', 'a6-reset:'.$grant->id, (string) config('authentication-proofs.key'));
    expect(DB::table('audit_logs')->get()->toJson())->not->toContain($pair, $secret, $account->password);
    a63Session($this, 'b');
    $this->post('/recovery/assisted/reset', a63Reset($this))->assertRedirect('/login');
    a63Session($this, 'a', $this->admin);
    $this->postJson('/admin/customers/'.$account->customer_id.'/recovery', $input)->assertConflict();
    expect(DB::table('customer_password_reset_grants')->count())->toBe(1);
});
it('resumes the original Guest approval if issuance audit fails before handoff delivery', function () {
    $input = a63Review($this, $this->guest, 'enrollment', a63Details());
    $fail = true;
    DB::listen(function ($q) use (&$fail) {
        if ($fail && str_starts_with($q->sql, 'insert into "audit_logs"') && in_array('guest-handoff.issued', $q->bindings, true)) {
            throw new RuntimeException('private-issue-canary');
        }
    });
    $this->postJson('/admin/customers/'.$this->guest.'/enrollment', $input)->assertStatus(500)->assertDontSee('private-issue-canary');
    expect(session('admin_review_result'))->toBeNull()->and(DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->count())->toBe(1);
    $saved = DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->first();
    $fail = false;
    $this->post('/admin/customers/'.$this->guest.'/enrollment', $input)->assertRedirect();
    expect(DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->first())->toEqual($saved)->and(DB::table('audit_logs')->where('action', 'guest-handoff.issued')->count())->toBe(1);
});
it('rejects account-state races at reviewed enrollment commit', function () {
    $input = a63Review($this, $this->guest, 'enrollment', a63Details());
    DB::table('auth_accounts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $this->guest, 'password' => Hash::make('fixture-password')]);
    $this->postJson('/admin/customers/'.$this->guest.'/enrollment', $input)->assertConflict();
    expect(DB::table('audit_logs')->where('action', 'guest-registration.approved.v2')->count())->toBe(0);
});
it('does not release an expired approval on Admin replay', function () {
    [$input,$handoff] = a63Guest($this);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(31));
    $this->postJson('/admin/customers/'.$this->guest.'/enrollment', $input)->assertConflict();
    expect(DB::table('audit_logs')->where('action', 'guest-handoff.issued')->count())->toBe(1);
});
it('keeps reset consumption and password replacement atomic when the final audit fails', function () {
    $account = Customers::account();
    [$pair,$input] = a63Recovery($this, $account);
    a63Session($this, 'b');
    $reset = a63Reset($this);
    $fail = true;
    DB::listen(function ($q) use (&$fail) {
        if ($fail && str_starts_with($q->sql, 'insert into "audit_logs"') && in_array('customer_password_reset', $q->bindings, true)) {
            throw new RuntimeException('private-reset-canary');
        }
    });
    $this->postJson('/recovery/assisted/reset', $reset)->assertStatus(500)->assertDontSee('private-reset-canary');
    expect(DB::table('customer_password_reset_grants')->value('consumed_at'))->toBeNull()->and(Hash::check(' exact-password ', $account->fresh()->password))->toBeTrue();
    $fail = false;
    $this->post('/recovery/assisted/reset', $reset)->assertRedirect('/login');
});
it('shows expired pairing without stale authority and offers assistance only when enabled', function () {
    a63Session($this, 'b');
    $this->post('/recovery/assisted')->assertRedirect();
    $pair = a63Page($this, '/recovery/assisted')['pair'];
    Cache::forget('a6-pair:'.hash_hmac('sha256', $pair, (string) config('authentication-proofs.key')));
    $page = a63Page($this, '/recovery/assisted');
    expect($page['stage'])->toBe('expired')->and($page['pair'])->toBeNull()->and($page['continuation'])->toBeNull();
    expect(a63Page($this, '/recovery')['assisted_available'])->toBeTrue();
    config(['admin-review.enabled' => false]);
    expect(a63Page($this, '/recovery')['assisted_available'])->toBeFalse();
});
