<?php

use App\Enums\FirstQualifyingState;
use App\Enums\MemberStatus;
use App\Models\AuthAccount;
use App\Models\Customer;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Fixtures\IdentityAudit;

uses()->group('models', 'm0');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('M0 tests require the isolated PostgreSQL database and schema owner.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT session_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
});

afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

function m0Customer(array $attributes = []): Customer
{
    $customer = new Customer;
    foreach (array_replace(['display_name' => 'Identity fixture'], $attributes) as $key => $value) {
        $customer->setAttribute($key, $value);
    }
    $customer->save();

    return $customer;
}

function m0Operator(?Customer $customer = null): Operator
{
    $operator = new Operator;
    $operator->display_name = 'Operator fixture';
    $operator->role_reference = 'Admin';
    $operator->customer_id = $customer?->getKey();
    $operator->save();

    return $operator;
}

function m0Account(Customer|Operator $owner): AuthAccount
{
    $account = new AuthAccount;
    $account->setAttribute($owner instanceof Customer ? 'customer_id' : 'operator_id', $owner->getKey());
    $account->email = Str::uuid().'@example.test';
    $account->password = 'test-only-password';
    $account->save();

    return $account;
}

it('maps only the M0 identity tables with guarded UUIDs and precise housekeeping timestamps', function (string $class, string $table) {
    $model = new $class;
    expect($model->getTable())->toBe($table)
        ->and($model->getKeyName())->toBe('id')
        ->and($model->getKeyType())->toBe('string')
        ->and($model->getIncrementing())->toBeFalse()
        ->and($model->usesTimestamps())->toBeTrue()
        ->and($model->getCreatedAtColumn())->toBe('created_at')
        ->and($model->getUpdatedAtColumn())->toBe('updated_at')
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')
        ->and($model->getGuarded())->toBe(['*'])
        ->and($model->getFillable())->toBe([])
        ->and($model->getTouchedRelations())->toBe([])
        ->and($model->getConnectionName())->toBeNull();
    expect(fn () => $model->fill(['id' => (string) Str::uuid(), 'password' => 'untrusted', 'customer_id' => (string) Str::uuid()]))->toThrow(MassAssignmentException::class);
    $casts = ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    $casts += match ($class) {
        Customer::class => ['registered_at' => 'immutable_datetime', 'first_qualifying_completed_at' => 'immutable_datetime',
            'first_qualifying_verified_at' => 'immutable_datetime', 'first_qualifying_completed_on' => 'immutable_date:Y-m-d',
            'member_status' => MemberStatus::class, 'first_qualifying_state' => FirstQualifyingState::class],
        AuthAccount::class => ['email_verified_at' => 'immutable_datetime', 'disabled_at' => 'immutable_datetime', 'password' => 'hashed'],
        default => [],
    };
    foreach ($casts as $field => $cast) {
        expect($model->getCasts()[$field])->toBe($cast);
    }
    expect(method_exists($model, 'notifications'))->toBeFalse();
    if ($class !== AuthAccount::class) {
        expect($model)->not->toBeInstanceOf(Authenticatable::class);
        expect(method_exists($model, 'getAuthPassword'))->toBeFalse();
    }
})->with([[Customer::class, 'customers'], [Operator::class, 'operators'], [AuthAccount::class, 'auth_accounts']]);

it('generates business UUIDv4 and preserves supplied UUIDs and no-op timestamps', function () {
    $customer = m0Customer();
    $operator = m0Operator();
    expect(Str::isUuid($customer->id, 4))->toBeTrue()->and(Str::isUuid($operator->id, 4))->toBeTrue();
    $id = (string) Str::uuid7();
    $supplied = m0Customer(['id' => $id]);
    $before = $supplied->fresh()->updated_at->format('Y-m-d H:i:s.u');
    $this->travel(2)->seconds();
    $supplied->save();
    expect($supplied->fresh()->updated_at->format('Y-m-d H:i:s.u'))->toBe($before);
    $supplied->display_name = 'Changed';
    IdentityAudit::change($supplied, fn () => $supplied->save());
    expect($supplied->fresh()->getKey())->toBe($id)
        ->and($supplied->fresh()->updated_at->format('Y-m-d H:i:s.u'))->not->toBe($before);
    $this->travelBack();
});

it('casts every Customer evidence field without inventing membership or timestamp precision', function () {
    $verifier = m0Operator();
    $instant = CarbonImmutable::parse('2026-09-28T00:00:00.123456+13:00')->utc();
    $customer = m0Customer([
        'registered_at' => $instant, 'member_status' => MemberStatus::Active, 'registration_source' => 'verified_test',
        'first_qualifying_state' => FirstQualifyingState::FirstConfirmed,
        'first_qualifying_completed_on' => '2026-09-28', 'first_qualifying_completed_at' => $instant,
        'first_qualifying_source_reference' => 'historical:test', 'first_qualifying_verified_by' => $verifier->id,
        'first_qualifying_verified_at' => $instant,
    ])->fresh();
    foreach (['created_at', 'updated_at', 'registered_at', 'first_qualifying_completed_at', 'first_qualifying_verified_at'] as $field) {
        expect($customer->$field)->toBeInstanceOf(CarbonImmutable::class);
    }
    expect($customer->registered_at->format('Y-m-d H:i:s.u'))->toBe('2026-09-27 11:00:00.123456')
        ->and($customer->toArray()['first_qualifying_completed_on'])->toBe('2026-09-28')
        ->and($customer->member_status)->toBe(MemberStatus::Active)
        ->and($customer->first_qualifying_state)->toBe(FirstQualifyingState::FirstConfirmed)
        ->and($customer->toArray()['member_status'])->toBe('Active')
        ->and($customer->firstQualifyingVerifier->is($verifier))->toBeTrue()
        ->and($verifier->verifiedFirstEvidenceCustomers()->first()->is($customer))->toBeTrue();
    $guest = m0Customer()->fresh();
    foreach (['member_status', 'registered_at', 'first_qualifying_state', 'first_qualifying_completed_on', 'first_qualifying_completed_at', 'first_qualifying_verified_at', 'firstQualifyingVerifier', 'authAccount'] as $field) {
        expect($guest->$field)->toBeNull();
    }
    $dateOnly = m0Customer(['first_qualifying_state' => FirstQualifyingState::FirstConfirmed,
        'first_qualifying_completed_on' => '2024-02-29', 'first_qualifying_source_reference' => 'import:date-only',
        'first_qualifying_verified_by' => $verifier->id, 'first_qualifying_verified_at' => $instant])->fresh();
    expect($dateOnly->first_qualifying_completed_at)->toBeNull()->and($dateOnly->toArray()['first_qualifying_completed_on'])->toBe('2024-02-29');
});

it('matches the M0 enum vocabularies and rejects unknown in-memory values', function () {
    foreach ([MemberStatus::class => 'ck_customers_member_status', FirstQualifyingState::class => 'ck_customers_first_state'] as $enum => $constraint) {
        $definition = DB::selectOne('SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conname=?', [$constraint])->definition;
        preg_match_all("/'([^']+)'::text/", $definition, $matches);
        expect($matches[1])->toBe(array_column($enum::cases(), 'value'));
    }
    $customer = new Customer;
    expect(fn () => $customer->setAttribute('member_status', 'VIP'))->toThrow(ValueError::class);
    expect(fn () => $customer->setAttribute('first_qualifying_state', 'guessed'))->toThrow(ValueError::class);
});

it('eager loads both authentication targets and optional inverses without granting portal switching', function () {
    $member = m0Customer(['registered_at' => '2026-09-14', 'member_status' => MemberStatus::Inactive, 'registration_source' => 'test']);
    $other = m0Customer();
    $operator = m0Operator($member);
    $second = m0Operator($member);
    $unlinked = m0Operator();
    $memberAccount = m0Account($member);
    $operatorAccount = m0Account($operator);
    $accounts = AuthAccount::with(['customer.authAccount', 'operator.customer', 'operator.authAccount'])->get()->keyBy('id');
    expect($accounts[$memberAccount->id]->customer->is($member))->toBeTrue()
        ->and($accounts[$memberAccount->id]->operator)->toBeNull()
        ->and($accounts[$operatorAccount->id]->operator->is($operator))->toBeTrue()
        ->and($accounts[$operatorAccount->id]->customer)->toBeNull()
        ->and($accounts[$operatorAccount->id]->operator->customer->is($member))->toBeTrue()
        ->and($operator->authAccount->is($operatorAccount))->toBeTrue()
        ->and($member->authAccount->is($memberAccount))->toBeTrue()
        ->and($second->authAccount)->toBeNull()
        ->and($unlinked->customer)->toBeNull();
    $customers = Customer::with(['operators.customer', 'authAccount'])->get()->keyBy('id');
    expect($customers[$member->id]->operators->modelKeys())->toEqualCanonicalizing([$operator->id, $second->id])
        ->and($customers[$other->id]->operators)->toHaveCount(0)
        ->and($customers[$other->id]->authAccount)->toBeNull();
});

it('retains Laravel credential contracts hashes secret hiding and provider compatibility', function () {
    $account = m0Account(m0Operator())->fresh();
    expect($account)->toBeInstanceOf(Authenticatable::class)->toBeInstanceOf(MustVerifyEmail::class)->toBeInstanceOf(CanResetPassword::class);
    expect(Str::isUuid($account->id))->toBeTrue()
        ->and($account->getAuthIdentifier())->toBe($account->id)
        ->and($account->getAuthPasswordName())->toBe('password')
        ->and(Hash::check('test-only-password', $account->getAuthPassword()))->toBeTrue();
    $hash = $account->password;
    $account->password = $hash;
    $account->save();
    expect($account->fresh()->password)->toBe($hash);
    $account->setRememberToken('revocable-test-token');
    $account->save();
    expect($account->fresh()->getRememberToken())->toBe('revocable-test-token')
        ->and($account->getRememberTokenName())->toBe('remember_token')
        ->and($account->toArray())->not->toHaveKeys(['password', 'remember_token'])
        ->and(json_decode($account->toJson(), true))->not->toHaveKeys(['password', 'remember_token']);
    $provider = app('auth')->createUserProvider('auth_accounts');
    expect($provider->retrieveById($account->id)->is($account))->toBeTrue()
        ->and($provider->retrieveByCredentials(['email' => $account->email, 'password' => 'test-only-password'])->is($account))->toBeTrue()
        ->and($provider->validateCredentials($account, ['password' => 'test-only-password']))->toBeTrue()
        ->and($provider->validateCredentials($account, ['password' => 'wrong']))->toBeFalse()
        ->and($provider->retrieveByToken($account->id, 'revocable-test-token')->is($account))->toBeTrue();
    $provider->updateRememberToken($account, 'rotated-token');
    expect($provider->retrieveByToken($account->id, 'revocable-test-token'))->toBeNull();
    $account->refresh()->setRememberToken(null);
    $account->save();
    // Laravel's credential getter returns an empty string for the nullable stored token.
    expect($account->fresh()->remember_token)->toBeNull()
        ->and($account->fresh()->getRememberToken())->toBe('');
});

it('supports framework verification and recovery helpers without sending mail or implementing workflows', function () {
    Notification::fake();
    $account = m0Account(m0Operator());
    expect($account->hasVerifiedEmail())->toBeFalse()
        ->and($account->getEmailForVerification())->toBe($account->email)
        ->and($account->getEmailForPasswordReset())->toBe($account->email);
    $account->sendEmailVerificationNotification();
    $account->sendPasswordResetNotification('test-token');
    Notification::assertSentTo($account, VerifyEmail::class);
    Notification::assertSentTo($account, ResetPassword::class);
    expect($account->markEmailAsVerified())->toBeTrue()
        ->and($account->fresh()->email_verified_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($account->fresh()->hasVerifiedEmail())->toBeTrue();
    expect($account->markEmailAsUnverified())->toBeTrue()->and($account->fresh()->email_verified_at)->toBeNull();
    expect(config('auth.guards.web'))->toBe(['driver' => 'session', 'provider' => 'auth_accounts'])
        ->and(config('auth.passwords.auth_accounts.table'))->toBe('password_reset_tokens');
});

it('keeps disabled state an explicit filter rather than pretending the provider enforces authorization', function () {
    $customer = m0Customer(['registered_at' => '2026-09-14', 'member_status' => MemberStatus::Inactive, 'registration_source' => 'test']);
    $disabled = m0Account($customer);
    $enabled = m0Account(m0Operator());
    $disabled->disabled_at = CarbonImmutable::parse('2026-09-28T00:00:00.123456+13:00')->utc();
    $disabled->save();
    expect(AuthAccount::enabled()->pluck('id')->all())->toBe([$enabled->id])
        ->and(AuthAccount::enabled()->whereKey($disabled->id)->exists())->toBeFalse()
        ->and(AuthAccount::find($disabled->id)->disabled_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($disabled->fresh()->disabled_at->format('Y-m-d H:i:s.u'))->toBe('2026-09-27 11:00:00.123456')
        ->and($customer->fresh()->member_status)->toBe(MemberStatus::Inactive);
    // Deliberate boundary: login/reset/middleware must reject disabled accounts in future workflows.
    $provider = app('auth')->createUserProvider('auth_accounts');
    expect($provider->retrieveById($disabled->id)->is($disabled))->toBeTrue();
    $disabled->disabled_at = null;
    $disabled->save();
    expect(AuthAccount::enabled()->count())->toBe(2);
});
