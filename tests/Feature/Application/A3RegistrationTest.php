<?php

use App\Enums\AuditActorKind;
use App\Services\CustomerService;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\Registration\FakeRegistrationSms;
use App\Support\Authentication\ProofSecrets;
use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use App\Support\Customers\RegistrationPhoneProof;
use App\Support\Services\ActorContext;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SystemClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation as Foundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\RegistrationFoundation;

uses()->group('a3');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('A3 requires the isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1',
        'registration.enabled' => true, 'registration.delivery' => 'fake']);
    app(Kernel::class);
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
});

function a3Details(array $changes = []): array
{
    return array_replace(['name' => 'New Member', 'date_of_birth' => '1958-12-04', 'phone' => '0211234567'], $changes);
}
function a3Token(): array
{
    return ['continuation' => session('registration_flow.token')];
}
function a3Complete(array $changes = []): array
{
    return array_replace(a3Token() + ['operation_key' => session('registration_flow.operation'),
        'password' => 'secure-password', 'password_confirmation' => 'secure-password'], $changes);
}
function a3Verified($test, array $details = []): void
{
    $test->get('/register')->assertOk();
    $test->post('/register', a3Details($details))->assertRedirect('/register');
    $test->post('/register/otp', a3Token())->assertRedirect('/register');
    $code = app(FakeRegistrationSms::class)->captured('+64211234567');
    // Real database wall-clock steps may reject verification safely. Re-submit only
    // the same code/continuation on the explicit retryable outcome, never mint new authority.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $response = $test->postJson('/register/otp/verify', a3Token() + ['code' => $code]);
        if ($response->status() !== 503) {
            break;
        }
        $response->assertJsonPath('error.code', 'temporarily_unavailable');
        usleep(250000);
    }
    $response->assertRedirect('/register');
}

it('renders only safe registration state and preserves raw name through normalization', function () {
    $this->get('/register')->assertInertia(fn (Assert $p) => $p->component('Auth/register')->where('stage', 'details')->missing('customer_id')->missing('code'));
    $this->post('/register', a3Details(['name' => " \tJose\u{0301}  Smith\t "]))->assertRedirect('/register');
    expect(session('registration_flow.identity.profile.display_name'))->toBe("\tJosé  Smith\t")
        ->and(session('registration_flow'))->not->toHaveKeys(['password', 'code']);
});

it('validates transport without creating domain state', function (array $changes) {
    $this->postJson('/register', a3Details($changes))->assertStatus(422);
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('phone_otp_challenges')->count())->toBe(0);
})->with([[['name' => '']], [['phone' => '']], [['phone' => '+61412345678']], [['date_of_birth' => '1958-02-30']],
    [['date_of_birth' => '']], [['email' => 'wrong']], [['customer_id' => 'browser-selected']]]);

it('registers without optional contacts and automatically authenticates the exact Active Customer', function () {
    a3Verified($this);
    $old = session()->getId();
    $this->post('/register/complete', a3Complete())->assertRedirect('/member');
    Auth::forgetGuards();
    $customer = DB::table('customers')->first();
    $account = DB::table('auth_accounts')->first();
    expect($customer->member_status)->toBe('Active')->and($customer->phone_verified_at)->not->toBeNull()
        ->and($customer->email)->toBeNull()->and($customer->home_address)->toBeNull()
        ->and($account->customer_id)->toBe($customer->id)->and(Hash::check('secure-password', $account->password))->toBeTrue()
        ->and(session()->getId())->not->toBe($old)->and(session()->has('registration_flow'))->toBeFalse()
        ->and(app(PrincipalResolver::class)->require(request())->ownerId)->toBe($customer->id);
    $this->assertAuthenticated();
    // Carry the regenerated cookie through subsequent HTTP requests.
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->get('/member')->assertOk();
    $this->get('/admin')->assertForbidden();
    expect(DB::table('phone_otp_challenges')->value('consumed_at'))->not->toBeNull()
        ->and(DB::table('notifications')->count())->toBe(1);
});

it('allows shared phone and does not fuzzy-match Guest names', function () {
    Customers::account(['display_name' => 'Other Person']);
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'new member', 'date_of_birth' => '1958-12-04', 'phone' => '+64211234567']);
    a3Verified($this);
    $this->post('/register/complete', a3Complete())->assertRedirect('/member');
    expect(DB::table('customers')->count())->toBe(3);
});

it('sends exact existing and ambiguous identities to review without OTP or merging', function (int $count, bool $registered) {
    for ($i = 0; $i < $count; $i++) {
        if ($registered) {
            Customers::account(['display_name' => 'New Member', 'date_of_birth' => '1958-12-04']);
        } else {
            DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'New Member', 'date_of_birth' => '1958-12-04']);
        }
    }
    $this->postJson('/register', a3Details())->assertStatus(409)->assertJsonPath('error.code', 'review_required');
    expect(DB::table('customers')->count())->toBe($count)->and(DB::table('phone_otp_challenges')->count())->toBe(0);
})->with([[1, true], [1, false], [2, false]]);

it('stores MAC only and enforces cooldown supersession and attempt exhaustion', function () {
    $this->post('/register', a3Details())->assertRedirect('/register');
    $this->post('/register/otp', a3Token())->assertRedirect('/register');
    $old = DB::table('phone_otp_challenges')->first();
    $code = app(FakeRegistrationSms::class)->captured('+64211234567');
    expect($old->code_mac)->not->toBe($code)->and(strlen($old->code_mac))->toBe(64);
    $this->postJson('/register/otp', a3Token())->assertStatus(429);
    Cache::flush();
    $this->post('/register/otp', a3Token())->assertRedirect('/register');
    expect(DB::table('phone_otp_challenges')->where('id', $old->id)->value('invalidated_at'))->not->toBeNull();
    $right = app(FakeRegistrationSms::class)->captured('+64211234567');
    $wrong = $right === '00000000' ? '11111111' : '00000000';
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/register/otp/verify', a3Token() + ['code' => $wrong])->assertStatus(409);
    }
    $this->postJson('/register/otp/verify', a3Token() + ['code' => $right])->assertStatus(409);
    expect(DB::table('phone_otp_challenges')->where('id', session('registration_flow.challenge'))->value('attempt_count'))->toBe(5);
});

it('refuses invalid session continuation and profile or phone substitution', function (string $field) {
    a3Verified($this);
    $this->postJson('/register/complete', a3Complete([$field => 'substituted']))->assertStatus(409);
    expect(DB::table('customers')->count())->toBe(0);
})->with(['continuation', 'operation_key', 'phone', 'customer_id', 'auth_account_id', 'name']);

it('invalidates the prior proof when details are restarted', function () {
    a3Verified($this);
    $old = session('registration_flow.challenge');
    $this->post('/register', a3Details(['phone' => '0221234567']))->assertRedirect('/register');
    expect(DB::table('phone_otp_challenges')->where('id', $old)->value('invalidated_at'))->not->toBeNull();
    $this->postJson('/register/complete', a3Complete())->assertStatus(409);
});

it('refuses consumed expired unsent or invalidated verification evidence', function (string $state) {
    $this->post('/register', a3Details())->assertRedirect('/register');
    if ($state === 'expired') {
        config(['registration.otp_seconds' => 1]);
    }
    $this->post('/register/otp', a3Token())->assertRedirect('/register');
    $id = session('registration_flow.challenge');
    $code = app(FakeRegistrationSms::class)->captured('+64211234567');
    if ($state === 'expired') {
        sleep(2); // Only this focused expiry test uses real database time.
    } elseif ($state === 'consumed') {
        $this->post('/register/otp/verify', a3Token() + ['code' => $code])->assertRedirect('/register');
        DB::table('phone_otp_challenges')->where('id', $id)->update(['consumed_at' => DB::raw('clock_timestamp()')]);
    } else {
        DB::table('phone_otp_challenges')->where('id', $id)->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
    }
    $this->postJson('/register/otp/verify', a3Token() + ['code' => $code])->assertStatus(409);
    $this->postJson('/register/complete', a3Complete())->assertStatus(409);
})->with(['expired', 'consumed', 'invalidated']);

it('rejects fake delivery in production or without explicit enablement', function (string $environment, bool $enabled, string $delivery) {
    $this->withoutMiddleware(PreventRequestForgery::class);
    app()->instance('env', $environment);
    config(['registration.enabled' => $enabled, 'registration.delivery' => $delivery]);
    $this->getJson('/register')->assertServiceUnavailable();
    $this->postJson('/register', a3Details())->assertServiceUnavailable();
    expect(DB::table('phone_otp_challenges')->count())->toBe(0);
})->with([['production', true, 'fake'], ['testing', false, 'fake'], ['testing', true, 'live'], ['staging', true, 'fake']]);

it('preserves existing portal ownership without account switching', function (string $type) {
    $account = Foundation::account($type);
    $this->actingAs($account);
    $response = $this->get('/register');
    $type === 'customer' ? $response->assertRedirect('/member') : $response->assertForbidden();
    $this->assertAuthenticatedAs($account);
})->with(['customer', 'operator']);

it('enforces configurable request send verification and completion throttles', function (string $action, string $path) {
    a3Verified($this);
    config(['registration.'.$action.'_attempts' => 1]);
    Cache::flush();
    $payload = $action === 'complete' ? a3Complete(['operation_key' => 'bad']) : a3Token() + ['code' => '00000000'];
    if ($action === 'complete') {
        // Valid authority but invalidated proof consumes completion budget.
        $payload = a3Complete();
        DB::table('phone_otp_challenges')->where('id', session('registration_flow.challenge'))->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
    }
    $this->postJson($path, $payload);
    $this->postJson($path, $payload)->assertStatus(429);
})->with([['send', '/register/otp'], ['verify', '/register/otp/verify'], ['complete', '/register/complete']]);

it('consumes a trusted Guest handoff preserving UUID and historical evidence and refuses reuse', function () {
    $guest = RegistrationFoundation::guest();
    $fact = (string) Str::uuid();
    DB::table('travel_day_facts')->insert(['id' => $fact, 'customer_id' => $guest['customer'], 'travel_date' => '2025-01-01',
        'source_type' => 'historical_import', 'imported_at' => now(), 'evidence_note' => 'Verified legacy attendance',
        'source_reference' => 'legacy-evidence', 'source_key' => 'legacy-day', 'verified_by' => $guest['operator'],
        'verified_at' => now(), 'validity_status' => 'Valid']);
    $before = DB::table('travel_day_facts')->where('id', $fact)->first();
    a3Verified($this, ['handoff' => $guest['handoff']]);
    $this->post('/register/complete', a3Complete())->assertRedirect('/member');
    expect(DB::table('customers')->count())->toBe(1)->and(DB::table('auth_accounts')->value('customer_id'))->toBe($guest['customer'])
        ->and(DB::table('travel_day_facts')->where('id', $fact)->first())->toEqual($before);
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->post('/logout')->assertRedirect('/login');
    Auth::forgetGuards();
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->postJson('/register', a3Details(['handoff' => $guest['handoff']]))->assertStatus(409);
});

it('rejects forged wrong-purpose and cross-profile Guest authority', function (string $kind) {
    $guest = RegistrationFoundation::guest();
    $handoff = $guest['handoff'];
    if ($kind === 'forged') {
        $handoff = $guest['customer'];
    } elseif ($kind === 'purpose') {
        $handoff = Crypt::encryptString(json_encode(['purpose' => 'recovery', 'approval' => $guest['customer']]));
    }
    $this->postJson('/register', a3Details(['handoff' => $handoff, 'name' => $kind === 'profile' ? 'Other Name' : 'New Member']))
        ->assertStatus(409)->assertJsonPath('error.code', 'review_required');
    expect(DB::table('auth_accounts')->count())->toBe(0);
})->with(['forged', 'purpose', 'profile']);

it('binds both continuation and Guest handoff to the original browser session', function () {
    $guest = RegistrationFoundation::guest();
    a3Verified($this, ['handoff' => $guest['handoff']]);
    $payload = a3Complete();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->postJson('/register/complete', $payload)->assertStatus(409);
    $this->postJson('/register', a3Details(['handoff' => $guest['handoff']]))->assertStatus(409);
    expect(DB::table('auth_accounts')->count())->toBe(0);
});

it('revalidates exact conflicts at completion and does not repair a matching legacy Guest', function () {
    a3Verified($this);
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'New Member', 'phone' => '+64211234567']);
    $this->postJson('/register/complete', a3Complete())->assertStatus(409)->assertJsonPath('error.code', 'review_required');
    expect(DB::table('customers')->value('date_of_birth'))->toBeNull()->and(DB::table('auth_accounts')->count())->toBe(0);
});

it('replays uncertain registration commit through the service without duplicate evidence', function () {
    a3Verified($this);
    $payload = a3Complete();
    $flow = session('registration_flow');
    $i = $flow['identity'];
    $identity = new RegistrationIdentity($i['intent_id'],
        new RegistrationData('New Member', '0211234567', '1958-12-04'), $i['evidence_reference'], CarbonImmutable::parse($i['expires_at']));
    $operation = new OperationContext('a3-registration:'.$flow['operation'],
        new ActorContext(AuditActorKind::System), 'a3-registration-v1', new JsonObject((object) []), new SystemClock);
    app(CustomerService::class)->registerNew($operation, $identity,
        new RegistrationPhoneProof($flow['challenge'], $flow['session']), 'secure-password');
    $audits = DB::table('audit_logs')->count();
    $this->postJson('/register/complete', a3Complete(['password' => 'different-password', 'password_confirmation' => 'different-password']))->assertStatus(409);
    $this->post('/register/complete', $payload)->assertRedirect('/member');
    expect(DB::table('customers')->count())->toBe(1)->and(DB::table('auth_accounts')->count())->toBe(1)
        ->and(DB::table('audit_logs')->count())->toBe($audits)->and(DB::table('notifications')->count())->toBe(1);
});

it('rolls back registration proof consumption and all domain effects when audit fails', function () {
    a3Verified($this);
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'insert into "audit_logs"')) {
            throw new RuntimeException('internal secret');
        }
    });
    $this->postJson('/register/complete', a3Complete())->assertStatus(500)->assertDontSee('internal secret');
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('auth_accounts')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)->and(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
});

it('fails safely when another coordinator holds authority without creating a second challenge', function () {
    $this->post('/register', a3Details())->assertRedirect('/register');
    $other = DB::connection('pgsql');
    $other->selectOne("SELECT pg_advisory_lock(hashtextextended('a3-enrollment-coordinator-v1', 0))");
    try {
        $this->postJson('/register/otp', a3Token())->assertServiceUnavailable();
        expect(DB::table('phone_otp_challenges')->count())->toBe(0);
    } finally {
        $other->selectOne("SELECT pg_advisory_unlock(hashtextextended('a3-enrollment-coordinator-v1', 0))");
    }
    $this->post('/register/otp', a3Token())->assertRedirect('/register');
    expect(DB::table('phone_otp_challenges')->count())->toBe(1);
});

it('does not expose credentials challenge MAC or opaque secrets in errors or props', function () {
    a3Verified($this);
    $flow = session('registration_flow');
    $this->get('/register')->assertInertia(fn (Assert $page) => $page->where('stage', 'complete')
        ->missing('identity')->missing('customer_id')->missing('code')->missing('password')->missing('challenge'));
    $this->postJson('/register/complete', a3Complete(['phone' => 'different']))->assertStatus(409)
        ->assertDontSee($flow['challenge'])->assertDontSee($flow['session'])->assertDontSee('secure-password')
        ->assertDontSee(DB::table('phone_otp_challenges')->value('code_mac'));
});

it('requires a valid confirmed password and never flashes secrets', function (string $password, string $confirmation) {
    a3Verified($this);
    $this->postJson('/register/complete', a3Complete(['password' => $password, 'password_confirmation' => $confirmation]))
        ->assertStatus(422)->assertDontSee('secret-password-value');
    expect(session()->getOldInput())->toBe([])->and(DB::table('customers')->count())->toBe(0);
})->with([['', ''], ['short', 'short'], ['secret-password-value', 'mismatch']]);

it('keeps optional fields optional but preserves valid supplied contact data', function () {
    a3Verified($this, ['email' => ' Person@Example.Test ', 'home_address' => ' 123 Street ']);
    $this->post('/register/complete', a3Complete())->assertRedirect('/member');
    expect(DB::table('customers')->value('email'))->toBe('person@example.test')
        ->and(DB::table('customers')->value('home_address'))->toBe('123 Street')
        ->and(DB::table('auth_accounts')->value('email_verified_at'))->toBeNull();
});

it('refuses code replay without incrementing verified attempts and permits explicit restart', function () {
    a3Verified($this);
    $id = session('registration_flow.challenge');
    $this->postJson('/register/otp/verify', a3Token() + ['code' => app(FakeRegistrationSms::class)->captured('+64211234567')])->assertStatus(409);
    expect(DB::table('phone_otp_challenges')->where('id', $id)->value('attempt_count'))->toBe(1);
    $this->post('/register/restart', a3Token())->assertRedirect('/register');
    expect(session('registration_flow'))->toBeNull()->and(DB::table('phone_otp_challenges')->where('id', $id)->value('invalidated_at'))->not->toBeNull();
});

it('uses CSRF protection and refuses GET mutations', function () {
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->postJson('/register', a3Details())->assertStatus(419);
    $this->get('/register/otp')->assertStatus(405);
    $this->get('/register/complete')->assertStatus(405);
});

it('leaves a failed delivery unsent and never verifies its captured code', function () {
    app()->instance(FakeRegistrationSms::class, new class extends FakeRegistrationSms
    {
        public function send(string $phone, #[SensitiveParameter] string $code): void
        {
            parent::send($phone, $code);
            expect(DB::connection()->transactionLevel())->toBe(0);
            throw new RuntimeException('sensitive provider details');
        }
    });
    $this->post('/register', a3Details())->assertRedirect('/register');
    $this->postJson('/register/otp', a3Token())->assertStatus(500)->assertDontSee('sensitive provider details');
    expect(DB::table('phone_otp_challenges')->value('sent_at'))->toBeNull();
    $this->postJson('/register/otp/verify', a3Token() + ['code' => app(FakeRegistrationSms::class)->captured('+64211234567')])->assertStatus(409);
});

it('rejects expired session intent authority without creating or verifying work', function () {
    $this->post('/register', a3Details())->assertRedirect('/register');
    $payload = a3Token();
    $this->travel(31)->minutes();
    $this->postJson('/register/otp', $payload)->assertStatus(409);
    expect(DB::table('phone_otp_challenges')->count())->toBe(0);
});

it('does not redirect automatic login outside the safe Member boundary', function (string $intended) {
    a3Verified($this);
    $this->withSession(['url.intended' => $intended])->post('/register/complete', a3Complete())->assertRedirect('/member');
    expect(session()->has('url.intended'))->toBeFalse();
})->with(['/member', '/admin', 'https://example.test', '/member/../admin']);

it('keeps proof evidence unchanged when database time precedes issued evidence and permits safe retry', function () {
    $this->post('/register', a3Details())->assertRedirect('/register');
    $flow = session('registration_flow');
    $i = $flow['identity'];
    $identity = new RegistrationIdentity($i['intent_id'], new RegistrationData('New Member', '0211234567', '1958-12-04'),
        $i['evidence_reference'], CarbonImmutable::parse($i['expires_at']));
    $id = (string) Str::uuid();
    $code = '01234567';
    // Fixture models timestamps written just before a database wall-clock step backwards.
    DB::table('phone_otp_challenges')->insert([
        'id' => $id, 'purpose' => 'registration', 'intent_id' => $identity->intentId,
        'phone_e164' => $identity->data->phone, 'context_digest' => $identity->contextDigest(),
        'session_binding_digest' => $flow['session'], 'key_id' => 'test-v1',
        'code_mac' => app(ProofSecrets::class)->mac($code, $id, 'registration', $identity->data->phone, $identity->contextDigest()),
        'attempt_limit' => 5, 'created_at' => DB::raw("clock_timestamp() + interval '1 second'"),
        'expires_at' => DB::raw("clock_timestamp() + interval '5 minutes'"),
    ]);
    DB::table('phone_otp_challenges')->where('id', $id)->update(['sent_at' => DB::raw('created_at')]);
    $this->withSession(['registration_flow' => [...$flow, 'challenge' => $id]]);
    session()->save();
    $this->postJson('/register/otp/verify', a3Token() + ['code' => $code])->assertServiceUnavailable()
        ->assertJsonPath('error.code', 'temporarily_unavailable')->assertDontSee('ck_phone_otp_times');
    $before = DB::table('phone_otp_challenges')->where('id', $id)->first();
    expect($before->attempt_count)->toBe(0)->and($before->verified_at)->toBeNull()
        ->and(DB::table('customers')->count())->toBe(0);
    usleep(1200000);
    $this->postJson('/register/otp/verify', a3Token() + ['code' => $code])->assertRedirect('/register');
    $after = DB::table('phone_otp_challenges')->where('id', $id)->first();
    expect($after->created_at)->toBe($before->created_at)->and($after->sent_at)->toBe($before->sent_at)
        ->and($after->attempt_count)->toBe(1)->and($after->verified_at)->not->toBeNull();
});
