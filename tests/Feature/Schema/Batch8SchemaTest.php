<?php

use App\Models\AuthAccount;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Batch0Job;

uses()->group('schema', 'batch8');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('Batch 8 preflight: '.json_encode([app()->environment(), DB::selectOne('SELECT current_database() AS db,current_user AS actor'), config('schema-privileges.owner_role')]));
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php')))])->assertExitCode(0);
    DB::purge('pgsql_runtime');
});

function batch8Runtime(Closure $work): mixed
{
    DB::setDefaultConnection('pgsql_runtime');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection('pgsql');
    }
}
function batch8Denied(Closure $write): void
{
    batch8Runtime(fn () => batch4Rejects($write, '42501'));
}

it('uses distinct non-superuser logins with owner-only ownership of every object', function () {
    $owner = config('schema-privileges.owner_role');
    $runtime = config('schema-privileges.runtime_role');
    $r = DB::connection('pgsql_runtime')->selectOne('SELECT session_user AS login,current_user AS actor,current_database() AS database');
    expect($r->login)->toBe($runtime);
    expect($r->actor)->toBe($runtime);
    expect($r->database)->toBe('tourism_platform_test');
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe($owner);
    foreach ([$owner, $runtime] as $role) {
        $r = DB::selectOne('SELECT rolsuper,rolcreaterole,rolcreatedb,rolreplication,rolbypassrls FROM pg_roles WHERE rolname=?', [$role]);
        foreach ((array) $r as $value) {
            expect($value)->toBeFalse();
        }
    }
    expect(DB::selectOne('SELECT count(*) AS count FROM pg_auth_members WHERE member=(SELECT oid FROM pg_roles WHERE rolname=?)', [$runtime])->count)->toBe(0);
    foreach (DB::select("SELECT pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relnamespace='public'::regnamespace AND relkind IN ('r','S')") as $object) {
        expect($object->owner)->toBe($owner);
    }
    expect(DB::selectOne('SELECT pg_get_userbyid(datdba) AS owner FROM pg_database WHERE datname=current_database()')->owner)->toBe($owner);
    expect(DB::selectOne("SELECT pg_get_userbyid(nspowner) AS owner FROM pg_namespace WHERE nspname='public'")->owner)->toBe($owner);
});

it('matches the table column sequence and function privilege manifest without changing the frozen schema', function () {
    $runtime = config('schema-privileges.runtime_role');
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(DB::table('pg_tables')->where('schemaname', 'public')->count())->toBe(31);
    expect(DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $matches[1])->count())->toBe(332);
    $immutable = ['audit_logs', 'system_settings', 'membership_history', 'referral_relationships', 'referral_relationship_history', 'payments', 'sun_transactions', 'sun_redemption_allocations'];
    foreach ($matches[1] as $table) {
        $p = DB::selectOne("SELECT has_table_privilege(?,?,'SELECT') AS r,has_table_privilege(?,?,'INSERT') AS i,has_table_privilege(?,?,'UPDATE') AS u,has_table_privilege(?,?,'DELETE') AS d,has_table_privilege(?,?,'TRUNCATE') AS t,has_table_privilege(?,?,'TRIGGER') AS tr,has_any_column_privilege(?,?,'UPDATE') AS cu", array_merge(...array_fill(0, 7, [$runtime, $table])));
        expect($p->r)->toBeTrue();
        expect($p->i)->toBeTrue();
        expect($p->u)->toBeFalse();
        expect($p->d)->toBeFalse();
        expect($p->t)->toBeFalse();
        expect($p->tr)->toBeFalse();
        expect($p->cu)->toBe(! in_array($table, $immutable, true));
        expect(DB::selectOne("SELECT has_column_privilege(?,?,'id','UPDATE') AS allowed", [$runtime, $table])->allowed)->toBeFalse();
    }
    foreach (['password_reset_tokens', 'sessions', 'jobs', 'failed_jobs', 'cache', 'cache_locks'] as $table) {
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $privilege) {
            expect(DB::selectOne('SELECT has_table_privilege(?,?,?) AS allowed', [$runtime, $table, $privilege])->allowed)->toBeTrue();
        }
    }
    foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
        expect(DB::selectOne('SELECT has_table_privilege(?,?,?) AS allowed', [$runtime, 'migrations', $privilege])->allowed)->toBeFalse();
    }
    foreach (['jobs_id_seq', 'failed_jobs_id_seq', 'migrations_id_seq'] as $sequence) {
        expect(DB::selectOne("SELECT has_sequence_privilege(?,?,'USAGE') AS allowed", [$runtime, $sequence])->allowed)->toBe($sequence !== 'migrations_id_seq');
        expect(DB::selectOne("SELECT has_sequence_privilege(?,?,'UPDATE') AS allowed", [$runtime, $sequence])->allowed)->toBeFalse();
    }
    $functions = DB::select("SELECT oid::regprocedure::text AS signature,proname,prosecdef,proconfig,pg_get_userbyid(proowner) AS owner,prorettype='trigger'::regtype AS trigger,has_function_privilege(?,oid,'EXECUTE') AS allowed FROM pg_proc WHERE pronamespace='public'::regnamespace", [$runtime]);
    expect($functions)->toHaveCount(41);
    foreach ($functions as $f) {
        expect($f->owner)->toBe(config('schema-privileges.owner_role'));
        expect($f->allowed)->toBe(! $f->trigger);
        expect($f->prosecdef)->toBe(in_array($f->proname, ['guard_referral_history_version', 'lock_referral_context', 'guard_financial_write', 'guard_refund_return_write'], true));
        if ($f->prosecdef) {
            expect($f->proconfig)->toContain('search_path=pg_catalog, public, pg_temp');
        }
    }
});

it('rejects DDL registry writes role escalation and guard bypass from runtime', function (string $sql) {
    batch8Denied(fn () => DB::unprepared($sql));
})->with([
    'ALTER TABLE public.customers ADD COLUMN unauthorized text', 'DROP TABLE public.notifications',
    'CREATE TABLE public.unauthorized (id integer)', 'CREATE SCHEMA unauthorized', 'CREATE TEMP TABLE unauthorized (id integer)',
    'ALTER TABLE public.sun_transactions DISABLE TRIGGER ALL', 'ALTER TABLE public.customers OWNER TO tourism_runtime',
    'TRUNCATE public.jobs', 'TRUNCATE public.sun_transactions', 'DELETE FROM public.auth_accounts', 'DELETE FROM public.customers',
    'SELECT * FROM public.migrations', "INSERT INTO public.migrations (migration,batch) VALUES ('forged',999)",
    'ALTER SEQUENCE public.jobs_id_seq RESTART WITH 1', "SELECT setval('public.jobs_id_seq',1)", "SELECT nextval('public.migrations_id_seq')",
    "SET session_replication_role = 'replica'", 'SET ROLE tourism_schema_owner', 'GRANT tourism_schema_owner TO tourism_runtime',
    'ALTER ROLE tourism_runtime SUPERUSER', 'SELECT * FROM pg_authid', 'SELECT public.guard_financial_write()',
    'ALTER FUNCTION public.guard_notification_event() SECURITY INVOKER',
]);

it('denies UPDATE and DELETE on all immutable tables and protects source columns by grants', function () {
    foreach (['audit_logs', 'system_settings', 'membership_history', 'referral_relationships', 'referral_relationship_history', 'payments', 'sun_transactions', 'sun_redemption_allocations'] as $table) {
        batch8Denied(fn () => DB::statement('UPDATE public.'.$table.' SET id=id'));
        batch8Denied(fn () => DB::statement('DELETE FROM public.'.$table));
    }
    foreach (['auth_accounts' => 'customer_id', 'notifications' => 'payload', 'refunds' => 'confirmed_cash_refund_amount', 'sun_returns' => 'return_suns', 'manual_vip_grants' => 'expires_at', 'travel_day_facts' => 'source_key'] as $table => $column) {
        batch8Denied(fn () => DB::statement('UPDATE public.'.$table.' SET '.$column.'='.$column));
    }
});

it('preserves real session cache locks queue failed-job and password-recovery operations', function () {
    batch8Runtime(function () {
        $customer = batch3Insert('customers', ['display_name' => 'Runtime customer']);
        $account = batch2Account(['customer_id' => $customer]);
        DB::table('auth_accounts')->insert($account);
        $model = AuthAccount::query()->findOrFail($account['id']);
        $model->forceFill(['remember_token' => 'runtime-token'])->save();
        expect($model->fresh()->remember_token)->toBe('runtime-token');
        $container = new Container;
        $guard = Mockery::mock(Guard::class);
        $guard->shouldReceive('id')->andReturn($account['id']);
        $container->instance(Guard::class, $guard);
        $handler = new DatabaseSessionHandler(DB::connection(), 'sessions', 120, $container);
        expect($handler->write('runtime-session', 'payload'))->toBeTrue();
        expect($handler->read('runtime-session'))->toBe('payload');
        expect($handler->write('runtime-session', 'changed'))->toBeTrue();
        expect($handler->read('runtime-session'))->toBe('changed');
        expect($handler->destroy('runtime-session'))->toBeTrue();
        config(['cache.stores.database.connection' => 'pgsql_runtime', 'cache.stores.database.lock_connection' => 'pgsql_runtime', 'cache.prefix' => 'runtime_', 'queue.connections.database.connection' => 'pgsql_runtime', 'queue.failed.database' => 'pgsql_runtime']);
        $cache = Cache::store('database');
        $cache->put('key', 'value', 60);
        expect($cache->get('key'))->toBe('value');
        $cache->forget('key');
        $lock = $cache->lock('lock', 30);
        expect($lock->get())->toBeTrue();
        expect($lock->release())->toBeTrue();
        $queue = Queue::connection('database');
        $queue->push(new Batch0Job, '', 'runtime');
        $job = $queue->pop('runtime');
        expect($job)->not->toBeNull();
        $job->release(0);
        $job = $queue->pop('runtime');
        expect($job->attempts())->toBe(2);
        $provider = new DatabaseUuidFailedJobProvider(app('db'), 'pgsql_runtime', 'failed_jobs');
        $uuid = $provider->log('database', 'runtime', $job->getRawBody(), new RuntimeException('Runtime test'));
        $job->delete();
        expect($provider->find($uuid))->not->toBeNull();
        expect($provider->forget($uuid))->toBeTrue();
        DB::table('password_reset_tokens')->insert(['email' => 'runtime@example.test', 'token' => 'hashed']);
        DB::table('password_reset_tokens')->where('email', 'runtime@example.test')->update(['token' => 'new-hash']);
        expect(DB::table('password_reset_tokens')->where('email', 'runtime@example.test')->delete())->toBe(1);
    });
});

it('executes financial locks deferred checks audited corrections and valid return paths without immutable UPDATE grants', function () {
    batch8Runtime(function () {
        $f = batch6Fixture();
        $refund = batch3Insert('refunds', batch6Refund($f));
        DB::table('refunds')->where('id', $refund)->update(['status' => 'Succeeded', 'actual_cash_refund_amount' => '10', 'executed_at' => '2026-09-16', 'execution_reference' => 'verified-test']);
        $return = batch3Insert('sun_returns', batch6Return($f));
        DB::transaction(function () use ($f, $return) {
            batch3Insert('sun_transactions', batch6ReturnLedger($f, $return));
            DB::table('sun_returns')->where('id', $return)->update(['status' => 'Succeeded', 'executed_at' => '2026-09-16']);
        });
        expect(DB::table('sun_transactions')->sum('signed_suns'))->toBe(98);
        batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Redemption($f))); // missing allocation, not privilege denial
        batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Ledger($f))); // same-transaction audit required
        batch6Adjust($f, ['signed_suns' => -1, 'correction_of_transaction_id' => $f['credit']]);
        expect(DB::table('sun_transactions')->sum('signed_suns'))->toBe(97);
    });
});

it('retains referral source output snapshot FK and audit guards on restricted writes', function () {
    batch8Runtime(function () {
        $f = batch6OwnFixture();
        $event = batch3Insert('referral_reward_events', batch5Event($f));
        batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']));
        batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['own_reward_rate' => 99]));
        batch4Rejects(fn () => DB::table('customers')->where('id', $f['customer'])->update(['first_qualifying_completed_on' => '2026-09-26']));
        DB::transaction(function () use ($f, $event) {
            batch3Insert('sun_transactions', batch6Own($f));
            batch3Insert('sun_transactions', batch6Own($f, ['customer_id' => $f['referrer'], 'transaction_type' => 'referral_travel_reward', 'referral_reward_event_id' => $event]));
            batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
            DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']);
            DB::table('booking_participants')->where('id', $f['participant'])->update(['own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']);
        });
        expect(DB::table('sun_transactions')->count())->toBe(2);
        batch4Rejects(fn () => DB::table('auth_accounts')->insert(batch2Account()), '23514');
        batch4Rejects(fn () => batch3Insert('payments', batch6Payment($f, ['booking_id' => (string) Str::uuid()])), '23503');
    });
});

it('permits activity and outbox state updates while retaining grant and snapshot guards', function () {
    batch8Runtime(function () {
        $f = batch7Fixture();
        $grant = batch4Grant($f);
        $registration = batch3Insert('vip_activity_registrations', batch7Registration($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant]));
        batch4Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $registration)->update(['qualifying_days_snapshot' => 99]));
        $id = batch3Insert('notifications', batch7Notification($f, ['source_id' => $registration]));
        $token = (string) Str::uuid();
        DB::table('notifications')->where('id', $id)->update(batch7Lease($token));
        expect(DB::table('notifications')->where('id', $id)->where('claim_token', $token)->update(batch7Acknowledgement()))->toBe(1);
        DB::table('notifications')->where('id', $id)->update(['read_at' => '2026-09-16']);
        expect(DB::table('notifications')->where('id', $id)->value('read_at'))->not->toBeNull();
        batch4Rejects(fn () => DB::table('notifications')->where('id', $id)->update(['attempt_count' => -1]));
    });
});

it('denies unknown private objects and leaves future objects closed by default', function () {
    DB::statement('CREATE SCHEMA batch8_private');
    DB::statement('CREATE TABLE batch8_private.secret (value text)');
    DB::statement('CREATE TABLE public.batch8_future (id integer)');
    DB::statement('CREATE SEQUENCE public.batch8_future_seq');
    DB::statement("CREATE FUNCTION public.batch8_future_function() RETURNS integer LANGUAGE SQL AS 'SELECT 1'");
    try {
        foreach (['SELECT * FROM batch8_private.secret', 'SELECT * FROM public.batch8_future', 'SELECT public.batch8_future_function()', "SELECT nextval('public.batch8_future_seq')"] as $sql) {
            batch8Denied(fn () => DB::statement($sql));
        }
    } finally {
        DB::statement('DROP SCHEMA batch8_private CASCADE');
        DB::statement('DROP TABLE public.batch8_future');
        DB::statement('DROP SEQUENCE public.batch8_future_seq');
        DB::statement('DROP FUNCTION public.batch8_future_function()');
    }
});

it('rolls privilege migration back closed and rebuilds without changing schema contracts', function () {
    $columns = DB::select("SELECT table_name,column_name,data_type,is_nullable,column_default FROM information_schema.columns WHERE table_schema='public' ORDER BY table_name,ordinal_position");
    expect(DB::table('migrations')->count())->toBe(40);
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php'))), '--step' => 1])->assertExitCode(0);
    batch8Denied(fn () => DB::table('customers')->count());
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php')))])->assertExitCode(0);
    expect(DB::select("SELECT table_name,column_name,data_type,is_nullable,column_default FROM information_schema.columns WHERE table_schema='public' ORDER BY table_name,ordinal_position"))->toEqual($columns);
    $this->artisan('migrate:reset', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php')))])->assertExitCode(0);
    expect(DB::table('pg_tables')->where('schemaname', 'public')->pluck('tablename')->all())->toBe(['migrations']);
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php')))])->assertExitCode(0);
    batch8Runtime(fn () => expect(DB::table('customers')->count())->toBe(0));
});

it('fails before granting when the supplied role or owner contract is invalid', function () {
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php'))), '--step' => 1])->assertExitCode(0);
    $original = config('schema-privileges.runtime_role');
    config(['schema-privileges.runtime_role' => config('schema-privileges.owner_role')]);
    try {
        expect(fn () => $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php')))])->run())->toThrow(RuntimeException::class, 'Supply distinct');
    } finally {
        config(['schema-privileges.runtime_role' => $original]);
    }
    expect(DB::table('migrations')->count())->toBe(39);
    batch8Denied(fn () => DB::table('customers')->count());
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($p) => 'database/migrations/'.basename($p), glob(database_path('migrations/2026_09_1[234]_*.php')))])->assertExitCode(0);
});

it('restores data ownership grants and guards from an owner-created PostgreSQL archive', function () {
    $f = batch8Runtime(fn () => batch6Fixture());
    $container = getenv('SCHEMA_TEST_POSTGRES_CONTAINER') ?: 'tourism-membership-platform-postgres-1';
    $owner = config('schema-privileges.owner_role');
    $dump = new Process(['docker', 'exec', $container, 'pg_dump', '-U', $owner, '-d', 'tourism_platform_test', '--format=custom']);
    $dump->setTimeout(60);
    $dump->mustRun();
    $original = DB::table('customers')->where('id', $f['customer'])->value('display_name');
    DB::table('customers')->where('id', $f['customer'])->update(['display_name' => 'Restore rehearsal']);
    DB::purge('pgsql_runtime');
    $restore = new Process(['docker', 'exec', '-i', $container, 'pg_restore', '-U', $owner, '-d', 'tourism_platform_test', '--clean', '--if-exists', '--exit-on-error']);
    $restore->setInput($dump->getOutput());
    $restore->setTimeout(60);
    $restore->mustRun();
    expect(DB::table('customers')->where('id', $f['customer'])->value('display_name'))->toBe($original);
    expect(DB::table('migrations')->count())->toBe(40);
    expect(DB::selectOne("SELECT count(*) AS count FROM pg_proc WHERE pronamespace='public'::regnamespace AND prosecdef")->count)->toBe(4);
    batch8Runtime(function () use ($f) {
        expect(DB::table('sun_transactions')->sum('signed_suns'))->toBe(97);
        batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Ledger($f)));
    });
    batch8Denied(fn () => DB::statement('ALTER TABLE customers ADD COLUMN forbidden text'));
    batch8Denied(fn () => DB::table('sun_transactions')->update(['signed_suns' => 500]));
});
