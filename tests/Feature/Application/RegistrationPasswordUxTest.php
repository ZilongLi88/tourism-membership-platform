<?php

use App\Support\Application\HttpErrors;
use App\Support\Application\Registration\RegistrationFlow;
use App\Support\Application\Registration\RegistrationPassword;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['database.connections.password_ux' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'authentication-proofs.key' => bin2hex(random_bytes(32)), 'authentication-proofs.key_id' => 'isolated-ux']);
    DB::setDefaultConnection('password_ux');
    DB::connection()->getPdo()->sqliteCreateFunction('clock_timestamp', fn () => now()->utc()->format('Y-m-d H:i:s'));
    DB::connection()->getSchemaBuilder()->create('phone_otp_challenges', function (Blueprint $table) {
        $table->string('id')->primary();
        foreach (['verified_at', 'invalidated_at', 'consumed_at', 'expires_at'] as $field) {
            $table->string($field)->nullable();
        }
    });
    $this->databaseManager = DB::getFacadeRoot();
    $connection = DB::connection();
    $audit = Mockery::mock(Builder::class);
    $audit->shouldReceive('whereIn', 'whereRaw')->andReturnSelf();
    $audit->shouldReceive('exists')->andReturn(false);
    DB::shouldReceive('table')->with('audit_logs')->andReturn($audit);
    DB::shouldReceive('connection')->andReturn($connection);
    DB::shouldReceive('table')->with('phone_otp_challenges')->andReturnUsing(fn () => $connection->table('phone_otp_challenges'));
});

afterEach(function () {
    $this->databaseManager->purge('password_ux');
});

function passwordUxFailure(array $data): ValidationException
{
    try {
        RegistrationPassword::validate(Request::create('/register/complete', 'POST', $data));
    } catch (ValidationException $error) {
        return $error;
    }
    throw new RuntimeException('Expected validation failure.');
}

it('localizes invalid and mismatched passwords without disclosing values', function (array $data, string $field) {
    $error = passwordUxFailure($data);
    foreach (['en', 'zh'] as $locale) {
        $fields = RegistrationPassword::fields($error, $locale);
        expect($fields)->toHaveKey($field);
        foreach ($data as $value) {
            if (is_string($value) && $value !== '') {
                expect(str_contains(json_encode($fields), $value))->toBeFalse();
            }
        }
    }
})->with([
    [['password' => '', 'password_confirmation' => ''], 'password'],
    [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
    [['password' => 'fictional-password-A', 'password_confirmation' => 'fictional-password-B'], 'password_confirmation'],
    [['password' => 'fictional-password-A'], 'password_confirmation'],
    [['password' => ['invalid'], 'password_confirmation' => ['invalid']], 'password'],
]);

it('accepts a valid local password without altering or persisting it', function () {
    $data = ['password' => 'fictional-valid-password', 'password_confirmation' => 'fictional-valid-password'];
    $request = Request::create('/register/complete', 'POST', $data);
    RegistrationPassword::validate($request);
    expect($request->all() === $data)->toBeTrue();
    expect(RegistrationPassword::requirements()['minimum'])->toBe(8);
});

it('preserves the service rejection of an already hashed password', function () {
    $value = Hash::make('fictional-only-password');
    $error = passwordUxFailure(['password' => $value, 'password_confirmation' => $value]);
    expect(RegistrationPassword::fields($error, 'en'))->toHaveKey('password');
});

function passwordUxRequest(string $state): Request
{
    $request = Request::create('/register/complete', 'POST');
    $request->headers->set('X-Inertia', 'true');
    $request->headers->set('X-Registration-Locale', 'en');
    $request->attributes->set('_application_request_id', 'fictional-password-ux');
    $session = app('session')->driver('array');
    $session->setPreviousUrl('http://localhost/register');
    $request->setLaravelSession($session);
    app('redirect')->setSession($session);
    $id = (string) Str::uuid();
    DB::table('phone_otp_challenges')->insert(['id' => $id, 'verified_at' => now()->utc()->format('Y-m-d H:i:s'),
        'expires_at' => now()->utc()->addMinutes($state === 'proof_expired' ? -1 : 5)->format('Y-m-d H:i:s')]);
    $session->put('registration_flow', ['identity' => ['intent_id' => (string) Str::uuid(), 'expires_at' => now()->addMinutes($state === 'intent_expired' ? -1 : 30)->toIso8601String()],
        'session' => hash_hmac('sha256', 'a3-enrollment:'.$session->getId(), config('app.key')),
        'token' => 'fictional-continuation', 'operation' => 'fictional-operation', 'challenge' => $id]);

    return $request;
}

it('returns invalid passwords to Step 3 while the intent and verified proof remain valid', function () {
    $request = passwordUxRequest('valid');
    $request->session()->setPreviousUrl('http://localhost/login');
    $response = app(HttpErrors::class)->render(passwordUxFailure(['password' => 'short', 'password_confirmation' => 'short']), $request);
    expect($response->getStatusCode())->toBe(303);
    expect($response->getTargetUrl())->toEndWith('/register?locale=en');
    expect($request->session()->get('errors')->has('password'))->toBeTrue();
    expect($request->session()->has('_old_input'))->toBeFalse();
    $page = app(RegistrationFlow::class)->page($request);
    expect($page['stage'])->toBe('complete');
    expect($page['restart_reason'])->toBeNull();
    expect(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
});

it('provides restart guidance without extending expired intents or proofs', function (string $state, string $stage, string $reason) {
    $request = passwordUxRequest($state);
    $before = $request->session()->get('registration_flow');
    $page = app(RegistrationFlow::class)->page($request);
    expect($page['stage'])->toBe($stage);
    expect($page['restart_reason'])->toBe($reason);
    expect($page['operation_key'])->toBeNull();
    expect($request->session()->get('registration_flow'))->toBe($before);
    expect(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
})->with([['intent_expired', 'details', 'intent_unavailable'], ['proof_expired', 'otp', 'proof_expired']]);

it('retains the configured production strength and uncompromised checks', function () {
    app()->instance('env', 'production');
    expect(RegistrationPassword::requirements()['minimum'])->toBe(12);
    $verifier = Mockery::mock(UncompromisedVerifier::class);
    $verifier->shouldReceive('verify')->once()->andReturn(true);
    app()->instance(UncompromisedVerifier::class, $verifier);
    $error = passwordUxFailure(['password' => 'fictional-lowercase-only', 'password_confirmation' => 'fictional-lowercase-only']);
    expect(RegistrationPassword::fields($error, 'en'))->toHaveKey('password');
    RegistrationPassword::validate(Request::create('/register/complete', 'POST', ['password' => 'Fictional-Only-123!', 'password_confirmation' => 'Fictional-Only-123!']));
});
