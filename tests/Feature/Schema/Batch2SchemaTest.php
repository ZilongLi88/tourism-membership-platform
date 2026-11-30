<?php

use App\Models\AuthAccount;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\QueryException;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch2');

function batch2MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(
        fn ($path) => 'database/migrations/'.basename($path),
        array_merge(glob(database_path('migrations/2026_09_12_*.php')), glob(database_path('migrations/2026_09_13_0000*.php'))),
    )], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Schema tests require the isolated tourism_platform_test PostgreSQL database.');
    }
    $this->artisan('migrate:fresh', batch2MigrationOptions())->assertExitCode(0);
});

function batch2Identity(string $type): string
{
    $id = (string) Str::uuid();
    $row = ['id' => $id, 'display_name' => 'Test identity'];
    if ($type === 'customer') {
        $row += ['registered_at' => '2026-09-13 01:00:00+00', 'registration_source' => 'test', 'member_status' => 'Active', 'email' => 'shared@example.test'];
    } else {
        $row += ['role_reference' => 'Admin'];
    }
    DB::table($type === 'customer' ? 'customers' : 'operators')->insert($row);

    return $id;
}

function batch2Account(array $overrides = []): array
{
    return array_replace([
        'id' => (string) Str::uuid(), 'email' => Str::uuid().'@example.test', 'password' => Hash::make('test-password'),
    ], $overrides);
}

function batch2Rejects(Closure $write, string $state, ?string $constraint = null): void
{
    try {
        DB::transaction($write);
        test()->fail('Invalid write was accepted.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0])->toBe($state);
        if ($constraint !== null) {
            expect($e->getMessage())->toContain($constraint);
        }
    }
}

it('migrates and rebuilds the full prefix while rolling back only Batch 2 safely', function () {
    $expected = ['audit_logs', 'auth_accounts', 'cache', 'cache_locks', 'customers', 'failed_jobs', 'jobs', 'manual_vip_grants', 'migrations', 'operators', 'password_reset_tokens', 'sessions', 'system_settings'];
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    expect($tables())->toBe($expected);
    expect(DB::table('migrations')->count())->toBe(13);
    $customer = batch2Identity('customer');
    DB::table('password_reset_tokens')->insert(['email' => 'test@example.test', 'token' => 'test']);
    $this->artisan('migrate:rollback', batch2MigrationOptions(['--step' => 2]))->assertExitCode(0);
    expect(Schema::hasTable('auth_accounts'))->toBeFalse();
    expect(Schema::hasTable('sessions'))->toBeFalse();
    expect(DB::table('customers')->where('id', $customer)->exists())->toBeTrue();
    expect(DB::table('password_reset_tokens')->count())->toBe(1);
    expect(DB::selectOne("SELECT to_regprocedure('public.guard_auth_account_identity()') AS name")->name)->toBeNull();
    $this->artisan('migrate', batch2MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate', batch2MigrationOptions())->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(13);
    expect($tables())->toBe($expected);
    $this->artisan('migrate:reset', batch2MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch2MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:fresh', batch2MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_values(array_intersect($tables(), $matches[1])))->toBe(['audit_logs', 'customers', 'manual_vip_grants', 'operators', 'system_settings']);
    expect(Schema::hasTable('booking_participants'))->toBeFalse();
});

it('preserves exact account and session column contracts and defaults', function () {
    $expected = [
        'auth_accounts' => [
            'id' => 'uuid', 'customer_id' => 'uuid?', 'operator_id' => 'uuid?', 'email' => 'character varying(255)',
            'email_verified_at' => 'timestamp(6) with time zone?', 'password' => 'character varying(255)',
            'remember_token' => 'character varying(100)?', 'disabled_at' => 'timestamp(6) with time zone?',
            'created_at' => 'timestamp(6) with time zone', 'updated_at' => 'timestamp(6) with time zone',
        ],
        'sessions' => ['id' => 'character varying(255)', 'user_id' => 'uuid?', 'ip_address' => 'character varying(45)?',
            'user_agent' => 'text?', 'payload' => 'text', 'last_activity' => 'bigint'],
    ];
    foreach ($expected as $table => $columns) {
        $actual = DB::select('SELECT attname, format_type(atttypid, atttypmod) AS type, attnotnull
            FROM pg_attribute WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum', ["public.$table"]);
        expect(collect($actual)->mapWithKeys(fn ($c) => [$c->attname => $c->type.($c->attnotnull ? '' : '?')])->all())->toBe($columns);
    }
    $defaults = DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', array_keys($expected))
        ->whereNotNull('column_default')->orderBy('column_name')->get();
    expect($defaults->map(fn ($c) => $c->table_name.'.'.$c->column_name)->all())->toBe(['auth_accounts.created_at', 'auth_accounts.updated_at']);
    foreach ($defaults as $column) {
        expect(strtolower($column->column_default))->toBeIn(['current_timestamp', 'now()']);
    }
});

it('installs exact named indexes, immediate FKs, NULL-distinct uniqueness and XOR', function () {
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', ['auth_accounts', 'sessions'])->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe([
        'ix_sessions_last_activity', 'ix_sessions_user_id', 'pk_auth_accounts', 'pk_sessions',
        'uq_auth_accounts_customer_id', 'uq_auth_accounts_email', 'uq_auth_accounts_operator_id',
    ]);
    foreach (['ix_sessions_last_activity' => '(last_activity)', 'ix_sessions_user_id' => '(user_id)',
        'uq_auth_accounts_customer_id' => '(customer_id)', 'uq_auth_accounts_operator_id' => '(operator_id)', 'uq_auth_accounts_email' => '(email)'] as $name => $columns) {
        expect($indexes[$name])->toContain($columns);
    }
    $constraints = collect(DB::select("SELECT conname, contype, confdeltype, confupdtype, convalidated, condeferrable,
        pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conrelid IN ('auth_accounts'::regclass, 'sessions'::regclass)"))->keyBy('conname');
    expect($constraints->where('contype', 'c'))->toHaveCount(7);
    expect($constraints->where('contype', 'u'))->toHaveCount(3);
    expect($constraints->where('contype', 'p'))->toHaveCount(2);
    expect($constraints->where('contype', 'f'))->toHaveCount(3);
    expect($constraints['ck_auth_accounts_identity_xor']->definition)->toContain('customer_id IS NOT NULL', '<>', 'operator_id IS NOT NULL');
    foreach (['customer_id', 'operator_id'] as $column) {
        $fk = $constraints['fk_auth_accounts_'.$column];
        expect([$fk->confdeltype, $fk->confupdtype, $fk->convalidated, $fk->condeferrable])->toBe(['r', 'r', true, false]);
    }
    $fk = $constraints['fk_sessions_user_id'];
    expect([$fk->confdeltype, $fk->confupdtype, $fk->convalidated, $fk->condeferrable])->toBe(['c', 'r', true, false]);
    $unique = DB::select("SELECT indnullsnotdistinct FROM pg_index WHERE indexrelid IN
        ('uq_auth_accounts_customer_id'::regclass, 'uq_auth_accounts_operator_id'::regclass)");
    foreach ($unique as $index) {
        expect($index->indnullsnotdistinct)->toBeFalse();
    }
});

it('accepts exactly one target and rejects both or neither', function (bool $customer, bool $operator, bool $valid) {
    $row = batch2Account(['customer_id' => $customer ? batch2Identity('customer') : null, 'operator_id' => $operator ? batch2Identity('operator') : null]);
    if ($valid) {
        DB::table('auth_accounts')->insert($row);
        expect(DB::table('auth_accounts')->count())->toBe(1);
    } else {
        batch2Rejects(fn () => DB::table('auth_accounts')->insert($row), '23514', 'ck_auth_accounts_identity_xor');
    }
})->with([[false, false, false], [true, true, false], [true, false, true], [false, true, true]]);

it('enforces one account per target while preserving nullable uniqueness', function (string $type) {
    $column = $type.'_id';
    $id = batch2Identity($type);
    DB::table('auth_accounts')->insert(batch2Account([$column => $id]));
    batch2Rejects(fn () => DB::table('auth_accounts')->insert(batch2Account([$column => $id])), '23505', 'uq_auth_accounts_'.$column);
    DB::table('auth_accounts')->insert(batch2Account([$column => batch2Identity($type)]));
    DB::table('auth_accounts')->insert(batch2Account([$column => batch2Identity($type)]));
    expect(DB::table('auth_accounts')->count())->toBe(3);
})->with(['customer', 'operator']);

it('rejects invalid account references and restricts deleting or changing business target IDs', function (string $type) {
    $column = $type.'_id';
    $table = $type === 'customer' ? 'customers' : 'operators';
    batch2Rejects(fn () => DB::table('auth_accounts')->insert(batch2Account([$column => (string) Str::uuid()])), '23503', 'fk_auth_accounts_'.$column);
    $id = batch2Identity($type);
    DB::table('auth_accounts')->insert(batch2Account([$column => $id]));
    batch2Rejects(fn () => DB::table($table)->where('id', $id)->delete(), '23001');
    batch2Rejects(fn () => DB::table($table)->where('id', $id)->update(['id' => (string) Str::uuid()]), '23001');
})->with(['customer', 'operator']);

it('blocks target reassignment, switching type and removing linkage using direct SQL', function (string $type) {
    $id = batch2Identity($type);
    $column = $type.'_id';
    $otherType = $type === 'customer' ? 'operator' : 'customer';
    $row = batch2Account([$column => $id]);
    DB::table('auth_accounts')->insert($row);
    $other = batch2Identity($type);
    foreach ([[$column => $other], [$column => null], [$column => null, $otherType.'_id' => batch2Identity($otherType)]] as $change) {
        batch2Rejects(fn () => DB::table('auth_accounts')->where('id', $row['id'])->update($change), '23514', 'ck_auth_accounts_identity_immutable');
    }
    DB::table('auth_accounts')->where('id', $row['id'])->update([$column => $id, 'disabled_at' => now()]);
    DB::table('auth_accounts')->where('id', $row['id'])->update(['disabled_at' => null]);
    expect(DB::table('auth_accounts')->where('id', $row['id'])->value($column))->toBe($id);
})->with(['customer', 'operator']);

it('checks canonical email, nonblank password and finite timestamps', function (array $bad) {
    $row = batch2Account(['customer_id' => batch2Identity('customer')]);
    batch2Rejects(fn () => DB::table('auth_accounts')->insert(array_replace($row, $bad)), '23514');
})->with([
    [['email' => 'UPPER@example.test']], [['email' => ' padded@example.test ']], [['email' => ' ']], [['password' => ' ']],
    [['created_at' => 'infinity']], [['updated_at' => '-infinity']], [['email_verified_at' => 'infinity']], [['disabled_at' => '-infinity']],
]);

it('keeps login-email uniqueness separate from shared Customer contacts', function () {
    $one = batch2Identity('customer');
    $two = batch2Identity('customer');
    $row = batch2Account(['customer_id' => $one, 'email' => 'login@example.test']);
    DB::table('auth_accounts')->insert($row);
    batch2Rejects(fn () => DB::table('auth_accounts')->insert(batch2Account(['customer_id' => $two, 'email' => $row['email']])), '23505', 'uq_auth_accounts_email');
    DB::table('auth_accounts')->insert(batch2Account(['customer_id' => $two]));
    expect(DB::table('customers')->where('email', 'shared@example.test')->count())->toBe(2);
    DB::table('customers')->where('id', $one)->update(['member_status' => 'Inactive']);
    DB::table('auth_accounts')->where('id', $row['id'])->update(['disabled_at' => now(), 'email' => 'new@example.test']);
    expect(DB::table('customers')->where('id', $one)->value('member_status'))->toBe('Inactive');
    expect(DB::table('customers')->where('id', $one)->value('email'))->toBe('shared@example.test');
});

it('persists the technical Eloquent principal with UUIDs hashes hidden secrets and precise immutable dates', function () {
    $account = new AuthAccount;
    $account->customer_id = batch2Identity('customer');
    $account->email = 'model@example.test';
    $account->password = 'test-password';
    $account->remember_token = 'test-remember';
    $account->email_verified_at = '2026-09-13 01:02:03.123456';
    $account->save();
    $id = $account->getKey();
    expect(Str::isUuid($id))->toBeTrue();
    expect($account->getIncrementing())->toBeFalse();
    expect($account->getKeyType())->toBe('string');
    $account->refresh();
    expect(Hash::check('test-password', $account->password))->toBeTrue();
    expect($account->email_verified_at)->toBeInstanceOf(CarbonImmutable::class);
    expect($account->email_verified_at->format('u'))->toBe('123456');
    expect($account->toArray())->not->toHaveKeys(['password', 'remember_token']);
    expect($account->isFillable('customer_id'))->toBeFalse();
    expect($account->isFillable('operator_id'))->toBeFalse();
    $account->disabled_at = now();
    $account->save();
    expect($account->getKey())->toBe($id);
    $provider = app('auth')->createUserProvider('auth_accounts');
    expect($provider->retrieveById($id)->getAuthIdentifier())->toBe($id);
    $account->customer_id = batch2Identity('customer');
    batch2Rejects(fn () => $account->save(), '23514');
});

it('enforces session references and cascades privileged account deletion only into sessions', function () {
    $customer = batch2Identity('customer');
    $row = batch2Account(['customer_id' => $customer]);
    DB::table('auth_accounts')->insert($row);
    $session = ['id' => 'opaque-session-id', 'payload' => 'serialized', 'last_activity' => 2200000000];
    batch2Rejects(fn () => DB::table('sessions')->insert($session + ['user_id' => $customer]), '23503');
    DB::table('sessions')->insert($session + ['user_id' => $row['id']]);
    DB::table('sessions')->insert(['id' => 'anonymous', 'payload' => '', 'last_activity' => 2200000000]);
    batch2Rejects(fn () => DB::table('sessions')->insert($session), '23505');
    batch2Rejects(fn () => DB::table('sessions')->insert(['id' => 'missing-payload']), '23502');
    batch2Rejects(fn () => DB::table('sessions')->where('id', $session['id'])->update(['user_id' => (string) Str::uuid()]), '23503');
    batch2Rejects(fn () => DB::table('auth_accounts')->where('id', $row['id'])->update(['id' => (string) Str::uuid()]), '23001');
    // Migration-owner operation tests FK semantics; runtime DELETE privilege is separate.
    DB::table('auth_accounts')->where('id', $row['id'])->delete();
    expect(DB::table('sessions')->pluck('id')->all())->toBe(['anonymous']);
    expect(DB::table('customers')->where('id', $customer)->exists())->toBeTrue();
});

it('supports standard database session handlers across connections with UUID and anonymous principals', function (bool $authenticated) {
    $id = null;
    if ($authenticated) {
        $row = batch2Account(['operator_id' => batch2Identity('operator')]);
        DB::table('auth_accounts')->insert($row);
        $id = $row['id'];
    }
    $container = new Container;
    $guard = Mockery::mock(Guard::class);
    $guard->shouldReceive('id')->andReturn($id);
    $container->instance(Guard::class, $guard);
    $this->travelTo(now()->setDate(2040, 1, 1));
    $writer = new DatabaseSessionHandler(DB::connection('pgsql'), 'sessions', 120, $container);
    expect($writer->write('opaque-session-id', 'first payload'))->toBeTrue();
    expect(DB::table('sessions')->value('user_id'))->toBe($id);
    expect(DB::table('sessions')->value('last_activity'))->toBeGreaterThan(2147483647);
    config(['database.connections.batch2_reader' => config('database.connections.pgsql')]);
    try {
        $reader = new DatabaseSessionHandler(DB::connection('batch2_reader'), 'sessions', 120, $container);
        expect($reader->read('opaque-session-id'))->toBe('first payload');
        $writer->write('opaque-session-id', 'updated payload');
        expect($reader->read('opaque-session-id'))->toBe('updated payload');
        $this->travel(7201)->seconds();
        expect($reader->read('opaque-session-id'))->toBe('');
        $reader->gc(7200);
        expect(DB::table('sessions')->count())->toBe(0);
        $writer->setExists(false)->write('logout-session', 'test');
        $reader->destroy('logout-session');
        expect(DB::table('sessions')->count())->toBe(0);
    } finally {
        DB::purge('batch2_reader');
    }
})->with([true, false]);

it('round-trips encrypted session data through the configured Laravel session manager', function () {
    config(['session.driver' => 'database', 'session.connection' => 'pgsql', 'session.table' => 'sessions', 'session.encrypt' => true]);
    $manager = app('session');
    $manager->forgetDrivers();
    $store = $manager->driver('database');
    $store->start();
    $store->put('message', 'private test payload');
    $id = $store->getId();
    $store->save();
    expect(DB::table('sessions')->where('id', $id)->value('payload'))->not->toContain('private test payload');
    $manager->forgetDrivers();
    $reader = $manager->driver('database');
    $reader->setId($id);
    $reader->start();
    expect($reader->get('message'))->toBe('private test payload');
});

it('demonstrates runtime no-delete permissions using the environment-provided login', function () {
    $row = batch2Account(['customer_id' => batch2Identity('customer')]);
    DB::table('auth_accounts')->insert($row);
    // Batch 8 supplies the login; this prefix still tests only Batch 2 permissions.
    $role = '"'.str_replace('"', '""', config('schema-privileges.runtime_role')).'"';
    DB::statement("GRANT CONNECT ON DATABASE tourism_platform_test TO $role");
    DB::statement("GRANT USAGE ON SCHEMA public TO $role");
    DB::statement("GRANT SELECT, UPDATE ON public.auth_accounts TO $role");
    DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON public.sessions TO $role");
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    try {
        DB::table('auth_accounts')->where('id', $row['id'])->update(['disabled_at' => now()]);
        batch2Rejects(fn () => DB::table('auth_accounts')->where('id', $row['id'])->delete(), '42501');
        DB::table('sessions')->insert(['id' => 'runtime', 'user_id' => $row['id'], 'payload' => '', 'last_activity' => 2200000000]);
        DB::table('sessions')->where('id', 'runtime')->delete();
        expect(DB::table('auth_accounts')->where('id', $row['id'])->exists())->toBeTrue();
        expect(DB::selectOne('SELECT session_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    } finally {
        DB::setDefaultConnection('pgsql');
        DB::purge('pgsql_runtime');
        DB::statement("REVOKE ALL ON public.auth_accounts, public.sessions FROM $role");
    }
});
