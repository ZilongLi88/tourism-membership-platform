<?php

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Models\Customer;
use App\Support\Authentication\AccountCredentials;
use App\Support\Authentication\IdentityLookup;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Authentication\ProofConsumption;
use App\Support\Authentication\ProofSecrets;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\ServiceAccess;
use App\Support\Services\SystemClock;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses()->group('s5-amendment');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Amendment tests require isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
});

function s5Customer(array $values = []): string
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $id, 'display_name' => 'Jane Smith'] + $values);

    return $id;
}

function s5Account(string $customer, array $values = []): string
{
    $id = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $id, 'customer_id' => $customer, 'password' => Hash::make('secret-password')] + $values);

    return $id;
}

function s5Reject(Closure $fn, string $state = '23514'): void
{
    try {
        DB::transaction($fn);
        test()->fail('Invalid mutation accepted');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe($state);
    }
}

function s5Otp(array $values = []): array
{
    return array_replace([
        'id' => (string) Str::uuid(), 'intent_id' => (string) Str::uuid(), 'purpose' => 'registration',
        'phone_e164' => '+64211234567', 'context_digest' => str_repeat('a', 64), 'session_binding_digest' => str_repeat('b', 64),
        'code_mac' => str_repeat('c', 64), 'key_id' => 'test-v1', 'attempt_limit' => 5,
        'created_at' => now()->subSecond(), 'expires_at' => now()->addMinutes(5),
    ], $values);
}

function s5IdentityChange(string $id, array $changes): void
{
    DB::transaction(function () use ($id, $changes) {
        $before = DB::table('customers')->selectRaw('to_jsonb(customers) AS data')->where('id', $id)->lockForUpdate()->first();
        $before = json_decode($before->data, true);
        DB::table('customers')->where('id', $id)->update($changes);
        $after = DB::table('customers')->selectRaw('to_jsonb(customers) AS data')->where('id', $id)->first();
        $after = json_decode($after->data, true);
        $fields = ['display_name', 'date_of_birth', 'phone', 'phone_verified_at'];
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'entity_type' => 'Customer', 'entity_id' => $id, 'action' => 'customer_identity_changed',
            'actor_kind' => 'System', 'reason' => 'Verified test identity evidence', 'operation_key' => (string) Str::uuid(),
            'performed_at' => now(), 'before_values' => json_encode(array_intersect_key((array) $before, array_flip($fields))),
            'after_values' => json_encode(array_intersect_key((array) $after, array_flip($fields))),
        ]);
    });
}

function s5Grant(string $customer, string $account, array $values = []): array
{
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Recovery Admin', 'role_reference' => 'Admin']);
    $adminAccount = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $adminAccount, 'operator_id' => $operator, 'email' => Str::uuid().'@example.test', 'password' => 'hash-fixture', 'email_verified_at' => now()]);
    $grant = array_replace(['id' => (string) Str::uuid(), 'customer_id' => $customer, 'auth_account_id' => $account,
        'authorization_audit_id' => (string) Str::uuid(), 'token_digest' => hash('sha256', random_bytes(32)),
        'credential_state_digest' => str_repeat('a', 64), 'session_binding_digest' => str_repeat('b', 64),
        'created_at' => now()->subSecond(), 'expires_at' => now()->addMinutes(5), 'source' => 'admin_identity_review'], $values);
    DB::table('audit_logs')->insert(['id' => $grant['authorization_audit_id'], 'entity_type' => 'AuthAccount', 'entity_id' => $account,
        'action' => 'password_reset_authorized', 'reason' => 'Completed identity review', 'actor_kind' => 'Operator', 'performed_by' => $operator,
        'performed_at' => now(), 'operation_key' => (string) Str::uuid(), 'after_values' => json_encode([
            'customer_id' => $customer, 'source' => $grant['source'], 'grant_id' => $grant['id'],
            'identity_evidence_reference' => 'review/verified-test', 'authorizing_account_id' => $adminAccount,
        ])]);

    return $grant;
}

it('has exactly 23 amended business tables with 343 fields after the approved A7 amendment and separate 18 and 12 field proof tables', function () {
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $matches[1])->count())->toBe(343);
    expect(DB::table('pg_tables')->where('schemaname', 'public')->count())->toBe(33);
    foreach (['phone_otp_challenges' => 18, 'customer_password_reset_grants' => 12, 'customers' => 20, 'auth_accounts' => 10] as $table => $count) {
        expect(DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->count())->toBe($count);
    }
    $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'customers')->whereIn('column_name', ['date_of_birth', 'home_address', 'phone_verified_at'])->get();
    foreach ($columns as $column) {
        expect($column->is_nullable)->toBe('YES')->and($column->column_default)->toBeNull();
    }
    expect($columns->pluck('data_type', 'column_name')->all())->toEqual(['date_of_birth' => 'date', 'home_address' => 'text', 'phone_verified_at' => 'timestamp with time zone']);
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('indexname', ['ix_customers_login_name_birth', 'ix_customers_phone_present'])->pluck('indexdef');
    expect($indexes)->toHaveCount(2);
    foreach ($indexes as $definition) {
        expect($definition)->not->toContain('UNIQUE');
    }
});

it('preserves historical NULLs Active status and shared contacts and upgrades the same identity with audited new fields', function () {
    $id = s5Customer(['phone' => '+64211234567', 'registered_at' => now(), 'member_status' => 'Active', 'registration_source' => 'historical']);
    $other = s5Customer(['phone' => '+64211234567']);
    $model = Customer::findOrFail($id);
    expect($model->date_of_birth)->toBeNull()->and($model->phone_verified_at)->toBeNull()->and($model->email)->toBeNull()->and($model->home_address)->toBeNull();
    s5IdentityChange($id, ['date_of_birth' => '1958-12-04', 'home_address' => 'Optional address']);
    expect($model->fresh()->id)->toBe($id)->and($model->fresh()->member_status->value)->toBe('Active')
        ->and($model->fresh()->date_of_birth)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->fresh()->date_of_birth->format('Y-m-d'))->toBe('1958-12-04');
    expect(DB::table('customers')->whereIn('id', [$id, $other])->where('phone', '+64211234567')->count())->toBe(2);
    expect($model->getGuarded())->toBe(['*']);
});

it('rejects invalid profile data without making Active dependent on OTP', function (array $invalid) {
    s5Reject(fn () => s5Customer($invalid));
})->with([
    [['date_of_birth' => 'infinity']], [['home_address' => ' ']], [['home_address' => str_repeat('x', 1001)]],
    [['phone_verified_at' => now()]], [['phone' => '0211234567', 'phone_verified_at' => now()]], [['phone_verified_at' => 'infinity']],
]);

it('allows email-less Customer accounts while preserving Operator email and XOR ownership', function () {
    s5Account(s5Customer());
    s5Account(s5Customer());
    expect(DB::table('auth_accounts')->whereNull('email')->count())->toBe(2);
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Admin', 'role_reference' => 'Admin']);
    s5Reject(fn () => DB::table('auth_accounts')->insert(['id' => Str::uuid(), 'operator_id' => $operator, 'password' => 'hash']));
    s5Reject(fn () => s5Account(s5Customer(), ['email_verified_at' => now()]));
    s5Reject(fn () => s5Account(s5Customer(), ['operator_id' => $operator]));
    s5Reject(fn () => s5Account(DB::table('auth_accounts')->whereNotNull('customer_id')->value('customer_id')), '23505');
});

it('requires exact identity audit and clears verification and all outstanding proofs on phone change', function () {
    $customer = s5Customer(['phone' => '+64211234567', 'phone_verified_at' => now()]);
    $account = s5Account($customer);
    $challenge = s5Otp(['customer_id' => $customer, 'auth_account_id' => $account, 'purpose' => 'password_reset']);
    DB::table('phone_otp_challenges')->insert($challenge);
    DB::transaction(function () use ($customer, $account) {
        DB::table('customer_password_reset_grants')->insert(s5Grant($customer, $account));
    });
    s5Reject(fn () => DB::table('customers')->where('id', $customer)->update(['phone' => '+64221234567']));
    expect(DB::table('phone_otp_challenges')->value('invalidated_at'))->toBeNull();
    s5IdentityChange($customer, ['phone' => '+64221234567', 'phone_verified_at' => now()]);
    expect(Customer::find($customer)->phone_verified_at)->toBeNull();
    expect(DB::table('phone_otp_challenges')->value('invalidated_at'))->not->toBeNull();
    expect(DB::table('customer_password_reset_grants')->value('invalidated_at'))->not->toBeNull();
    s5IdentityChange($customer, ['phone' => '+64211234567']);
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $challenge['id'])->update(['attempt_count' => 1, 'verified_at' => now()]));
    expect(DB::table('audit_logs')->where('action', 'customer_identity_changed')->count())->toBe(2);
    expect(DB::table('audit_logs')->where('action', 'password_reset_authorized')->count())->toBe(1);
});

it('stores a sent verification attempt and consumes exactly once including the final allowed attempt', function () {
    $row = s5Otp(['attempt_limit' => 1]);
    DB::table('phone_otp_challenges')->insert($row);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['sent_at' => now()]);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['attempt_count' => 1, 'verified_at' => now()]);
    expect(DB::table('phone_otp_challenges')->where('id', $row['id'])->whereNull('consumed_at')->update(['consumed_at' => now()]))->toBe(1);
    expect(DB::table('phone_otp_challenges')->where('id', $row['id'])->whereNull('consumed_at')->update(['consumed_at' => now()]))->toBe(0);
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['consumed_at' => null]));
});

it('rejects expired exhausted unsent or forged OTP state and immutable evidence changes', function () {
    $expired = s5Otp(['created_at' => now()->subMinutes(10), 'expires_at' => now()->subMinute()]);
    DB::table('phone_otp_challenges')->insert($expired);
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $expired['id'])->update(['attempt_count' => 1]));
    $row = s5Otp(['attempt_limit' => 1]);
    DB::table('phone_otp_challenges')->insert($row);
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['verified_at' => now(), 'attempt_count' => 1]));
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['attempt_count' => 1]);
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['attempt_count' => 0]));
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['attempt_count' => 2]));
    s5Reject(fn () => DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['phone_e164' => '+64221234567']));
    s5Reject(fn () => DB::table('phone_otp_challenges')->insert(s5Otp(['code_mac' => '12345678'])));
    s5Reject(fn () => DB::table('phone_otp_challenges')->insert(s5Otp(['verified_at' => now()])));
});

it('allows shared OTP destinations but only one live challenge per purpose and intent', function () {
    $row = s5Otp();
    DB::table('phone_otp_challenges')->insert($row);
    DB::table('phone_otp_challenges')->insert(s5Otp());
    s5Reject(fn () => DB::table('phone_otp_challenges')->insert(s5Otp(['intent_id' => $row['intent_id']])), '23505');
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['invalidated_at' => now()]);
    DB::table('phone_otp_challenges')->insert(s5Otp(['intent_id' => $row['intent_id']]));
    expect(DB::table('phone_otp_challenges')->count())->toBe(3);
});

it('issues audited assisted reset grants without fabricating phone verification and consumes once', function () {
    $customer = s5Customer();
    $account = s5Account($customer);
    $grant = DB::transaction(function () use ($customer, $account) {
        $grant = s5Grant($customer, $account);
        DB::table('customer_password_reset_grants')->insert($grant);

        return $grant;
    });
    expect(Customer::find($customer)->phone_verified_at)->toBeNull();
    expect(DB::table('customer_password_reset_grants')->where('id', $grant['id'])->whereNull('consumed_at')->update(['consumed_at' => now()]))->toBe(1);
    expect(DB::table('customer_password_reset_grants')->where('id', $grant['id'])->whereNull('consumed_at')->update(['consumed_at' => now()]))->toBe(0);
    s5Reject(fn () => DB::table('customer_password_reset_grants')->where('id', $grant['id'])->update(['consumed_at' => null]));
    s5Reject(fn () => DB::table('customer_password_reset_grants')->where('id', $grant['id'])->update(['token_digest' => str_repeat('c', 64)]));
});

it('rejects reset grants with stale audits wrong ownership or expired consumption', function () {
    $customer = s5Customer();
    $account = s5Account($customer);
    $stale = s5Grant($customer, $account);
    s5Reject(fn () => DB::table('customer_password_reset_grants')->insert($stale));
    $grant = DB::transaction(function () use ($customer, $account) {
        $grant = s5Grant($customer, $account, ['created_at' => now()->subMinutes(10), 'expires_at' => now()->subMinute()]);
        DB::table('customer_password_reset_grants')->insert($grant);

        return $grant;
    });
    s5Reject(fn () => DB::table('customer_password_reset_grants')->where('id', $grant['id'])->update(['consumed_at' => now()->subMinutes(2)]));
    s5Reject(function () use ($account) {
        DB::table('customer_password_reset_grants')->insert(s5Grant(s5Customer(), $account));
    });
});

it('invalidates outstanding grants when credentials or disabled state change', function () {
    $customer = s5Customer();
    $account = s5Account($customer);
    DB::transaction(fn () => DB::table('customer_password_reset_grants')->insert(s5Grant($customer, $account)));
    DB::table('auth_accounts')->where('id', $account)->update(['disabled_at' => now()]);
    expect(DB::table('customer_password_reset_grants')->value('invalidated_at'))->not->toBeNull();
    s5Reject(fn () => DB::table('customer_password_reset_grants')->update(['consumed_at' => now()]));
});

it('resolves exact normalized names without routine phone and refuses to select ambiguous shared identities', function () {
    $customer = s5Customer(['date_of_birth' => '1958-12-04', 'phone' => '+64211234567']);
    $account = s5Account($customer);
    $lookup = new IdentityLookup;
    expect($lookup->customer(' Jane Smith ', '1958-12-04')->account->id)->toBe($account);
    expect($lookup->customer('jane smith', '1958-12-04')->account)->toBeNull();
    $second = s5Customer(['date_of_birth' => '1958-12-04', 'phone' => '+64221234567']);
    s5Account($second);
    expect($lookup->customer('Jane Smith', '1958-12-04')->ambiguous)->toBeTrue();
    expect($lookup->customer('Jane Smith', '1958-12-04', '021 123 4567')->account->id)->toBe($account);
    s5Customer(['date_of_birth' => '1958-12-04', 'phone' => '+64211234567']);
    $ambiguous = $lookup->customer('Jane Smith', '1958-12-04', '+64211234567');
    expect($ambiguous->ambiguous)->toBeTrue()->and($ambiguous->account)->toBeNull();
    expect(json_encode($ambiguous))->toBe(json_encode($lookup->customer('Missing Person', '1958-12-04')));
    expect(IdentityName::normalize(" Jose\u{0301} "))->toBe('José');
});

it('checks one selected password and rejects disabled or unresolved accounts without identifier details', function () {
    $customer = s5Customer(['date_of_birth' => '1958-12-04']);
    $account = s5Account($customer);
    $lookup = new IdentityLookup;
    $selection = $lookup->customer('Jane Smith', '1958-12-04');
    $credentials = new AccountCredentials;
    expect($credentials->verify($selection, 'secret-password'))->toBeTrue();
    expect($credentials->verify($selection, 'wrong'))->toBeFalse();
    DB::table('auth_accounts')->where('id', $account)->update(['disabled_at' => now()]);
    expect($credentials->verify($selection, 'secret-password'))->toBeFalse();
    expect($lookup->customer('Jane Smith', '1958-12-04')->account)->toBeNull();
    expect($credentials->verify($lookup->customer('Nobody', '1958-12-04'), 'wrong'))->toBeFalse();
});

it('preserves Operator email credentials and isolates the email password broker from Customers', function () {
    $customerAccount = s5Account(s5Customer(), ['email' => 'legacy@example.test']);
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Admin', 'role_reference' => 'Admin']);
    $account = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $account, 'operator_id' => $operator, 'email' => 'admin@example.test', 'password' => Hash::make('operator-password')]);
    $lookup = new IdentityLookup;
    expect($lookup->operator(' ADMIN@example.test ')->account->id)->toBe($account);
    expect((new AccountCredentials)->verify($lookup->operator('admin@example.test'), 'operator-password'))->toBeTrue();
    expect($lookup->operator('legacy@example.test')->account)->toBeNull();
    $provider = app('auth')->createUserProvider(config('auth.passwords.auth_accounts.provider'));
    expect($provider->retrieveByCredentials(['email' => 'legacy@example.test']))->toBeNull();
    expect($provider->retrieveByCredentials(['email' => 'admin@example.test'])->getAuthIdentifier())->toBe($account);
    expect(AuthAccount::find($customerAccount)->customer_id)->not->toBeNull();
});

it('normalizes canonical phone storage while limiting Phase 1 OTP to NZ mobiles', function (string $input, string $canonical, bool $otp) {
    $phone = PhoneNumber::parse($input);
    expect($phone->e164)->toBe($canonical)->and($phone->supportsPhaseOneOtp)->toBe($otp);
})->with([
    ['021 123 4567', '+64211234567', true], ['+64 21 123 4567', '+64211234567', true],
    ['+61 412 345 678', '+61412345678', false], ['+86 138 0013 8000', '+8613800138000', false], ['09 234 5678', '+6492345678', false],
]);

it('rejects short extension malformed and ambiguous phone inputs', function (string $input) {
    expect(fn () => PhoneNumber::parse($input))->toThrow(InvalidArgumentException::class);
})->with(['123', '0211234567 ext 1', 'not-a-phone', '+123', '']);

it('uses keyed purpose and destination bound OTP MACs and high entropy reset secrets', function () {
    $secrets = new ProofSecrets(str_repeat('k', 32));
    $code = $secrets->code();
    $mac = $secrets->mac($code, 'challenge', 'registration', '+64211234567', 'context');
    expect($code)->toMatch('/^[0-9]{8}$/')->and($mac)->toHaveLength(64)->not->toBe($code);
    expect($secrets->matches($code, $mac, 'challenge', 'registration', '+64211234567', 'context'))->toBeTrue();
    expect($secrets->matches($code, $mac, 'challenge', 'password_reset', '+64211234567', 'context'))->toBeFalse();
    expect($secrets->matches($code, $mac, 'challenge', 'registration', '+64221234567', 'context'))->toBeFalse();
    expect($secrets->resetToken())->toHaveLength(64)->not->toBe($secrets->resetToken());
});

it('enforces runtime positive grants and denies DDL secret rewriting and deletion', function () {
    $runtime = DB::connection('pgsql_runtime');
    $customer = s5Customer();
    $runtime->table('customers')->where('id', $customer)->update(['home_address' => 'Optional']);
    $row = s5Otp();
    $runtime->table('phone_otp_challenges')->insert($row);
    $runtime->table('phone_otp_challenges')->where('id', $row['id'])->update(['attempt_count' => 1]);
    expect($runtime->table('phone_otp_challenges')->value('attempt_count'))->toBe(1);
    foreach (['DELETE FROM public.phone_otp_challenges', 'UPDATE public.phone_otp_challenges SET code_mac=code_mac', 'DELETE FROM public.customer_password_reset_grants', 'ALTER TABLE public.customers ADD COLUMN forbidden text', 'CREATE TABLE public.forbidden(id int)', 'SELECT auth_foundation.guard_phone_otp()'] as $sql) {
        try {
            $runtime->statement($sql);
            $this->fail('Privilege bypass');
        } catch (PDOException $e) {
            expect($e->errorInfo[0])->toBe('42501');
        }
    }
});

it('rolls back an unused amendment and rebuilds it without touching historical migrations', function () {
    // Remove the later, empty S7, S8 and A7 compatibility layers before exercising the six-file S5 rollback.
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--step' => 6])->assertExitCode(0);
    $legacy = s5Customer();
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--step' => 6])->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(40);
    expect(DB::table('customers')->where('id', $legacy)->exists())->toBeTrue();
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(52);
    expect(Customer::find($legacy)->date_of_birth)->toBeNull();
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
});

it('refuses populated rollback before dropping grants guards or new data', function () {
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--step' => 6])->assertExitCode(0);
    s5Customer(['date_of_birth' => '1958-12-04']);
    expect(fn () => $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--step' => 6])->run())->toThrow(RuntimeException::class, 'Refusing populated');
    expect(DB::table('migrations')->count())->toBe(46);
    expect(DB::connection('pgsql_runtime')->table('customers')->count())->toBe(1);
});

function s5Operation(): OperationContext
{
    return new OperationContext((string) Str::uuid(),
        new ActorContext(AuditActorKind::System), 'auth-amendment-v1',
        new JsonObject((object) []), new SystemClock);
}

it('commits failed OTP attempts verifies MACs and atomically rolls consumption back with caller failure', function () {
    $secrets = new ProofSecrets(str_repeat('k', 32));
    $row = s5Otp();
    $code = '12345678';
    $row['code_mac'] = $secrets->mac($code, $row['id'], $row['purpose'], $row['phone_e164'], $row['context_digest']);
    DB::table('phone_otp_challenges')->insert($row);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['sent_at' => now()]);
    $proofs = new ProofConsumption(DB::connection(), $secrets, 'test-v1');
    expect($proofs->verifyOtp(s5Operation(), $row['id'], 'registration', $row['context_digest'], $row['session_binding_digest'], '00000000'))->toBeFalse();
    expect(DB::table('phone_otp_challenges')->value('attempt_count'))->toBe(1);
    expect($proofs->verifyOtp(s5Operation(), $row['id'], 'registration', $row['context_digest'], $row['session_binding_digest'], $code))->toBeTrue();
    $transactions = new Transactions(DB::connection());
    expect(fn () => $transactions->run(s5Operation(), function ($scope) use ($proofs, $row) {
        $proofs->consumeOtpInTransaction($scope, $row['id'], 'registration', $row['context_digest'], $row['session_binding_digest']);
        throw new RuntimeException('Later registration validation failed');
    }))->toThrow(RuntimeException::class);
    expect(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
    $consume = fn ($scope) => $proofs->consumeOtpInTransaction($scope, $row['id'], 'registration', $row['context_digest'], $row['session_binding_digest']);
    $transactions->run(s5Operation(), $consume);
    expect(fn () => $transactions->run(s5Operation(), $consume))->toThrow(ApplicationError::class);
});

it('binds reset consumption to session credential state and secret without resetting a password', function () {
    $customer = s5Customer();
    $account = s5Account($customer);
    $token = (new ProofSecrets(str_repeat('k', 32)))->resetToken();
    $grant = DB::transaction(function () use ($customer, $account, $token) {
        $grant = s5Grant($customer, $account, ['token_digest' => hash('sha256', $token)]);
        DB::table('customer_password_reset_grants')->insert($grant);

        return $grant;
    });
    $hash = DB::table('auth_accounts')->where('id', $account)->value('password');
    $proofs = new ProofConsumption(DB::connection(), new ProofSecrets(str_repeat('k', 32)), 'test-v1');
    $transactions = new Transactions(DB::connection());
    expect(fn () => $transactions->run(s5Operation(), fn ($scope) => $proofs->consumeResetInTransaction($scope, $grant['id'], $token, str_repeat('a', 64), 'wrong-session')))->toThrow(ApplicationError::class);
    $consume = fn ($scope) => $proofs->consumeResetInTransaction($scope, $grant['id'], $token, str_repeat('a', 64), str_repeat('b', 64));
    $transactions->run(s5Operation(), $consume);
    expect(fn () => $transactions->run(s5Operation(), $consume))->toThrow(ApplicationError::class);
    expect(DB::table('auth_accounts')->where('id', $account)->value('password'))->toBe($hash);
});

it('serializes proof consumers on separate PostgreSQL connections and refuses replay after the winner commits', function () {
    $row = s5Otp();
    DB::table('phone_otp_challenges')->insert($row);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['sent_at' => now()]);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['verified_at' => now(), 'attempt_count' => 1]);
    $owner = DB::connection();
    $runtime = DB::connection('pgsql_runtime');
    $owner->beginTransaction();
    try {
        $owner->table('phone_otp_challenges')->where('id', $row['id'])->lockForUpdate()->first();
        $runtime->statement("SET lock_timeout='100ms'");
        try {
            $runtime->table('phone_otp_challenges')->where('id', $row['id'])->whereNull('consumed_at')->update(['consumed_at' => now()]);
            $this->fail('Second consumer bypassed first row lock');
        } catch (PDOException $e) {
            expect($e->errorInfo[0])->toBe('55P03');
        }
        $owner->table('phone_otp_challenges')->where('id', $row['id'])->update(['consumed_at' => now()]);
        $owner->commit();
        expect($runtime->table('phone_otp_challenges')->where('id', $row['id'])->whereNull('consumed_at')->update(['consumed_at' => now()]))->toBe(0);
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        $runtime->statement("SET lock_timeout='0'");
    }
});

it('accepts OTP-backed grants only with matching consumed challenge and same-transaction audit', function () {
    $customer = s5Customer(['phone' => '+64211234567', 'phone_verified_at' => now()]);
    $account = s5Account($customer);
    $row = s5Otp(['customer_id' => $customer, 'auth_account_id' => $account, 'purpose' => 'password_reset']);
    DB::table('phone_otp_challenges')->insert($row);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['sent_at' => now()]);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['attempt_count' => 1, 'verified_at' => now()]);
    DB::transaction(function () use ($customer, $account, $row) {
        DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['consumed_at' => now()]);
        $grant = ['id' => (string) Str::uuid(), 'customer_id' => $customer, 'auth_account_id' => $account,
            'authorization_audit_id' => (string) Str::uuid(), 'token_digest' => hash('sha256', random_bytes(32)),
            'credential_state_digest' => str_repeat('a', 64), 'session_binding_digest' => $row['session_binding_digest'],
            'created_at' => now(), 'expires_at' => now()->addMinutes(5), 'source' => 'phone_otp'];
        DB::table('audit_logs')->insert(['id' => $grant['authorization_audit_id'], 'entity_type' => 'AuthAccount', 'entity_id' => $account,
            'action' => 'password_reset_authorized', 'actor_kind' => 'System', 'reason' => 'Matched OTP', 'operation_key' => (string) Str::uuid(), 'performed_at' => now(),
            'after_values' => json_encode(['grant_id' => $grant['id'], 'source' => 'phone_otp', 'customer_id' => $customer, 'challenge_id' => $row['id']])]);
        DB::table('customer_password_reset_grants')->insert($grant);
        s5Reject(function () use ($grant, $account, $customer, $row) {
            $duplicate = array_replace($grant, ['id' => (string) Str::uuid(), 'authorization_audit_id' => (string) Str::uuid(), 'token_digest' => hash('sha256', random_bytes(32))]);
            DB::table('audit_logs')->insert(['id' => $duplicate['authorization_audit_id'], 'entity_type' => 'AuthAccount', 'entity_id' => $account,
                'action' => 'password_reset_authorized', 'actor_kind' => 'System', 'reason' => 'Duplicate OTP output', 'operation_key' => (string) Str::uuid(), 'performed_at' => now(),
                'after_values' => json_encode(['grant_id' => $duplicate['id'], 'source' => 'phone_otp', 'customer_id' => $customer, 'challenge_id' => $row['id']])]);
            DB::table('customer_password_reset_grants')->insert($duplicate);
        });
    });
    expect(DB::table('customer_password_reset_grants')->count())->toBe(1);
});

it('supports runtime identity audits and proof invalidation while keeping Customer access independent of email', function () {
    DB::setDefaultConnection('pgsql_runtime');
    try {
        $customer = s5Customer(['phone' => '+64211234567', 'phone_verified_at' => now(), 'registered_at' => now(), 'member_status' => 'Active', 'registration_source' => 'test']);
        $account = s5Account($customer);
        DB::table('phone_otp_challenges')->insert(s5Otp(['customer_id' => $customer]));
        DB::transaction(fn () => DB::table('customer_password_reset_grants')->insert(s5Grant($customer, $account)));
        $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $customer, initiatingAccountId: $account);
        (new ServiceAccess)->customer(DB::connection(), $actor, $customer);
        s5IdentityChange($customer, ['phone' => '+64221234567']);
        expect(DB::table('phone_otp_challenges')->value('invalidated_at'))->not->toBeNull();
        expect(DB::table('customer_password_reset_grants')->value('invalidated_at'))->not->toBeNull();
        expect(Customer::find($customer)->phone_verified_at)->toBeNull();
        expect(DB::table('audit_logs')->count())->toBe(2);
        DB::table('auth_accounts')->where('id', $account)->update(['disabled_at' => now()]);
        expect(fn () => (new ServiceAccess)->customer(DB::connection(), $actor, $customer))->toThrow(ApplicationError::class, 'forbidden');
    } finally {
        DB::setDefaultConnection('pgsql');
    }
});

it('refuses international OTP verification even when a protected challenge was persisted', function () {
    $secrets = new ProofSecrets(str_repeat('k', 32));
    $row = s5Otp(['phone_e164' => '+61412345678']);
    $row['code_mac'] = $secrets->mac('12345678', $row['id'], $row['purpose'], $row['phone_e164'], $row['context_digest']);
    DB::table('phone_otp_challenges')->insert($row);
    DB::table('phone_otp_challenges')->where('id', $row['id'])->update(['sent_at' => now()]);
    $proofs = new ProofConsumption(DB::connection(), $secrets, 'test-v1');
    expect($proofs->verifyOtp(s5Operation(), $row['id'], 'registration', $row['context_digest'], $row['session_binding_digest'], '12345678'))->toBeFalse();
    expect(DB::table('phone_otp_challenges')->value('verified_at'))->toBeNull();
});

it('records verification for the current phone with immutable timestamp casts and retained audit evidence', function () {
    $customer = s5Customer(['phone' => '+64211234567']);
    s5IdentityChange($customer, ['phone_verified_at' => now()]);
    $model = Customer::findOrFail($customer);
    expect($model->phone_verified_at)->toBeInstanceOf(CarbonImmutable::class);
    expect($model->member_status)->toBeNull();
    expect($model->registered_at)->toBeNull();
    expect(DB::table('audit_logs')->where('entity_id', $customer)->count())->toBe(1);
    // Persistence of control evidence is separate from registration activation and benefits.
    expect(DB::table('membership_history')->count())->toBe(0);
});

it('matches every technical proof column type and nullable contract', function () {
    $time = 'timestamp(6) with time zone';
    $expected = [
        'phone_otp_challenges' => [
            'id' => 'uuid', 'purpose' => 'text', 'customer_id' => 'uuid?', 'auth_account_id' => 'uuid?', 'intent_id' => 'uuid',
            'phone_e164' => 'character varying(16)', 'context_digest' => 'character(64)', 'session_binding_digest' => 'character(64)', 'code_mac' => 'character(64)',
            'key_id' => 'character varying(32)', 'attempt_count' => 'integer', 'attempt_limit' => 'integer',
            'created_at' => $time, 'expires_at' => $time, 'sent_at' => $time.'?', 'verified_at' => $time.'?', 'consumed_at' => $time.'?', 'invalidated_at' => $time.'?',
        ],
        'customer_password_reset_grants' => [
            'id' => 'uuid', 'customer_id' => 'uuid', 'auth_account_id' => 'uuid', 'authorization_audit_id' => 'uuid',
            'token_digest' => 'character(64)', 'credential_state_digest' => 'character(64)', 'session_binding_digest' => 'character(64)',
            'created_at' => $time, 'expires_at' => $time, 'consumed_at' => $time.'?', 'invalidated_at' => $time.'?', 'source' => 'text',
        ],
    ];
    foreach ($expected as $table => $columns) {
        $rows = DB::select('SELECT attname, format_type(atttypid,atttypmod) AS type, attnotnull FROM pg_attribute WHERE attrelid=?::regclass AND attnum>0 AND NOT attisdropped ORDER BY attnum', ['public.'.$table]);
        expect(collect($rows)->mapWithKeys(fn ($r) => [$r->attname => $r->type.($r->attnotnull ? '' : '?')])->all())->toBe($columns);
    }
    foreach (DB::select("SELECT confdeltype,confupdtype FROM pg_constraint WHERE contype='f' AND conrelid IN ('phone_otp_challenges'::regclass,'customer_password_reset_grants'::regclass)") as $fk) {
        expect([$fk->confdeltype, $fk->confupdtype])->toBe(['r', 'r']);
    }
    $functions = DB::select("SELECT prosecdef,proconfig,has_function_privilege(?,oid,'EXECUTE') AS permitted FROM pg_proc WHERE pronamespace='auth_foundation'::regnamespace", [config('schema-privileges.runtime_role')]);
    expect($functions)->toHaveCount(6);
    foreach ($functions as $function) {
        expect($function->prosecdef)->toBeFalse()->and($function->permitted)->toBeFalse()->and($function->proconfig)->toContain('search_path=pg_catalog, public, pg_temp');
    }
});
