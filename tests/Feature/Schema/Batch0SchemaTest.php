<?php

use App\Models\AuthAccount;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Batch0Job;

uses()->group('schema', 'batch0');

// Keep Batch 0 prefix verification intact as later migrations are added.
function batch0MigrationOptions(): array
{
    return ['--database' => 'pgsql', '--force' => true, '--path' => array_map(
        fn ($path) => 'database/migrations/'.basename($path),
        glob(database_path('migrations/2026_09_12_20000*_create_technical_*_table.php')),
    )];
}

beforeEach(function () {
    $connection = DB::connection('pgsql');
    // Never migrate:fresh a database inherited from a developer's .env/DB_URL.
    if (! app()->environment('testing') || $connection->getDriverName() !== 'pgsql'
        || $connection->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Batch 0 schema tests require the isolated tourism_platform_test PostgreSQL database.');
    }
    $this->artisan('migrate:fresh', batch0MigrationOptions())->assertExitCode(0);
    config([
        'queue.connections.database.connection' => 'pgsql',
        'cache.stores.database.connection' => 'pgsql',
        'cache.stores.database.lock_connection' => 'pgsql',
        'cache.prefix' => 'batch0_test_',
    ]);
});

it('migrates cleanly, repeats safely, rolls back and rebuilds only Batch 0', function () {
    $expected = ['cache', 'cache_locks', 'failed_jobs', 'jobs', 'migrations', 'password_reset_tokens'];
    $tables = fn () => DB::table('information_schema.tables')->where('table_schema', 'public')
        ->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
    expect($tables())->toBe($expected);
    expect(DB::table('migrations')->count())->toBe(5);
    $this->artisan('migrate', batch0MigrationOptions())->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(5);
    $this->artisan('migrate:rollback', batch0MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    expect(DB::selectOne("SELECT to_regclass('public.jobs_id_seq') AS name")->name)->toBeNull();
    expect(DB::selectOne("SELECT to_regclass('public.failed_jobs_id_seq') AS name")->name)->toBeNull();
    $this->artisan('migrate', batch0MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    DB::table('cache')->insert(['key' => 'discardable', 'value' => 'test', 'expiration' => 2200000000]);
    $this->artisan('migrate:fresh', batch0MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    expect(DB::table('cache')->count())->toBe(0);
    expect(Schema::hasTable('sessions'))->toBeFalse();
    expect(Schema::hasTable('auth_accounts'))->toBeFalse();
    expect(DB::selectOne('SHOW TimeZone')->TimeZone)->toBe('UTC');
});

it('preserves exact PostgreSQL column types and nullability', function () {
    $expected = [
        'password_reset_tokens' => ['email' => 'character varying(255)', 'token' => 'character varying(255)', 'created_at' => 'timestamp(0) without time zone?'],
        'jobs' => ['id' => 'bigint', 'queue' => 'character varying(255)', 'payload' => 'text', 'attempts' => 'integer', 'reserved_at' => 'bigint?', 'available_at' => 'bigint', 'created_at' => 'bigint'],
        'failed_jobs' => ['id' => 'bigint', 'uuid' => 'character varying(255)', 'connection' => 'text', 'queue' => 'text', 'payload' => 'text', 'exception' => 'text', 'failed_at' => 'timestamp(0) without time zone'],
        'cache' => ['key' => 'character varying(255)', 'value' => 'text', 'expiration' => 'bigint'],
        'cache_locks' => ['key' => 'character varying(255)', 'owner' => 'character varying(255)', 'expiration' => 'bigint'],
        'migrations' => ['id' => 'integer', 'migration' => 'character varying(255)', 'batch' => 'integer'],
    ];
    foreach ($expected as $table => $columns) {
        $actual = DB::select('SELECT attname, format_type(atttypid, atttypmod) AS type, attnotnull
            FROM pg_attribute WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum', ["public.$table"]);
        expect(collect($actual)->mapWithKeys(fn ($c) => [$c->attname => $c->type.($c->attnotnull ? '' : '?')])->all())->toBe($columns);
    }
    $defaults = DB::table('information_schema.columns')->where('table_schema', 'public')
        ->whereNotNull('column_default')->get()->mapWithKeys(fn ($c) => [$c->table_name.'.'.$c->column_name => $c->column_default]);
    expect($defaults->keys()->sort()->values()->all())->toBe(['failed_jobs.failed_at', 'failed_jobs.id', 'jobs.id', 'migrations.id']);
    expect(strtolower($defaults['failed_jobs.failed_at']))->toContain('current_timestamp');
    foreach (['jobs.id', 'failed_jobs.id', 'migrations.id'] as $column) {
        expect($defaults[$column])->toContain('nextval');
    }
});

it('installs the named indexes and validated constraints without business foreign keys', function () {
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe([
        'ix_cache_expiration', 'ix_cache_locks_expiration', 'ix_failed_jobs_connection_queue_time', 'ix_jobs_queue',
        'migrations_pkey', 'pk_cache', 'pk_cache_locks', 'pk_failed_jobs', 'pk_jobs', 'pk_password_reset_tokens', 'uq_failed_jobs_uuid',
    ]);
    foreach (['ix_jobs_queue' => '(queue)', 'ix_cache_expiration' => '(expiration)', 'ix_cache_locks_expiration' => '(expiration)',
        'ix_failed_jobs_connection_queue_time' => '(connection, queue, failed_at)', 'uq_failed_jobs_uuid' => '(uuid)'] as $name => $columns) {
        expect($indexes[$name])->toContain($columns);
    }
    $constraints = collect(DB::select("SELECT conname, contype, convalidated, pg_get_constraintdef(oid) AS definition
        FROM pg_constraint WHERE connamespace = 'public'::regnamespace"))->keyBy('conname');
    expect($constraints->where('contype', 'f'))->toHaveCount(0);
    expect($constraints['ck_jobs_attempts']->definition)->toContain('attempts >= 0', 'attempts <= 65535');
    expect($constraints['ck_jobs_attempts']->convalidated)->toBeTrue();
    expect($constraints['uq_failed_jobs_uuid']->contype)->toBe('u');
    foreach (['cache', 'cache_locks', 'failed_jobs', 'jobs', 'password_reset_tokens'] as $table) {
        expect($constraints['pk_'.$table]->contype)->toBe('p');
    }
});

it('enforces the PostgreSQL attempts range', function (int $attempts, bool $valid) {
    $insert = fn () => DB::table('jobs')->insert([
        'queue' => 'test', 'payload' => '{}', 'attempts' => $attempts,
        'available_at' => 2200000000, 'created_at' => 2200000000,
    ]);
    if ($valid) {
        $insert();
        expect(DB::table('jobs')->value('attempts'))->toBe($attempts);
        expect(DB::table('jobs')->value('reserved_at'))->toBeNull();
    } else {
        try {
            $insert();
            test()->fail('Invalid attempts were accepted.');
        } catch (QueryException $e) {
            expect($e->errorInfo[0])->toBe('23514');
            expect($e->getMessage())->toContain('ck_jobs_attempts');
        }
    }
})->with([[-1, false], [0, true], [65535, true], [65536, false]]);

it('rejects duplicate primary and failed-job UUID keys and missing required data', function () {
    DB::table('password_reset_tokens')->insert(['email' => 'member@example.test', 'token' => 'hash']);
    expect(DB::table('password_reset_tokens')->value('created_at'))->toBeNull();
    expect(fn () => DB::table('password_reset_tokens')->insert(['email' => 'member@example.test', 'token' => 'another']))->toThrow(QueryException::class);
    expect(fn () => DB::table('jobs')->insert(['queue' => 'test']))->toThrow(QueryException::class);
    $failure = ['uuid' => 'test-uuid', 'connection' => 'database', 'queue' => 'test', 'payload' => '{}', 'exception' => 'test'];
    DB::table('failed_jobs')->insert($failure);
    expect(DB::table('failed_jobs')->value('failed_at'))->not->toBeNull();
    expect(fn () => DB::table('failed_jobs')->insert($failure))->toThrow(QueryException::class);
});

it('reserves, releases, retries and deletes real database queue transport', function () {
    $queue = Queue::connection('database');
    $queue->push(new Batch0Job, '', 'batch0');
    $job = $queue->pop('batch0');
    expect($job)->not->toBeNull();
    expect($job->attempts())->toBe(1);
    expect(DB::table('jobs')->value('reserved_at'))->not->toBeNull();
    expect($queue->pop('batch0'))->toBeNull();
    $job->release(0);
    $retry = $queue->pop('batch0');
    expect($retry->attempts())->toBe(2);
    $retry->fire();
    $retry->delete();
    expect($queue->size('batch0'))->toBe(0);
});

it('enqueues only after commit and discards rolled-back dispatches', function () {
    $queue = Queue::connection('database');
    DB::beginTransaction();
    $queue->push(new Batch0Job, '', 'batch0');
    expect($queue->size('batch0'))->toBe(0);
    DB::rollBack();
    expect($queue->size('batch0'))->toBe(0);
    DB::beginTransaction();
    $queue->push(new Batch0Job, '', 'batch0');
    expect($queue->size('batch0'))->toBe(0);
    DB::commit();
    expect($queue->size('batch0'))->toBe(1);
});

it('stores framework failures independently and retries through the standard command', function () {
    $queue = Queue::connection('database');
    $queue->push(new Batch0Job, '', 'batch0');
    $job = $queue->pop('batch0');
    $provider = app('queue.failer');
    $uuid = $provider->log('database', 'batch0', $job->getRawBody(), new RuntimeException('test failure'));
    $job->delete();
    expect($queue->size('batch0'))->toBe(0);
    expect($provider->find($uuid)->queue)->toBe('batch0');
    $this->artisan('queue:retry', ['id' => [$uuid]])->assertExitCode(0);
    expect($provider->find($uuid))->toBeNull();
    $retried = $queue->pop('batch0');
    expect($retried)->not->toBeNull();
    $retried->fire();
    $retried->delete();
    expect($queue->size('batch0'))->toBe(0);
});

it('round-trips cache values and expires entries after 2038', function () {
    $this->travelTo(now()->setDate(2040, 1, 1));
    $cache = Cache::store('database');
    $cache->put('payload', ['message' => '测试', 'count' => 3], 60);
    expect($cache->get('payload'))->toBe(['message' => '测试', 'count' => 3]);
    expect(DB::table('cache')->value('expiration'))->toBeGreaterThan(2147483647);
    $this->travel(61)->seconds();
    expect($cache->get('payload'))->toBeNull();
    expect(DB::table('cache')->count())->toBe(0);
});

it('coordinates owner-matched cache locks and permits expired lease takeover', function () {
    $this->travelTo(now()->setDate(2040, 1, 1));
    $cache = Cache::store('database');
    $first = $cache->lock('scanner', 60);
    $other = $cache->lock('scanner', 60);
    expect($first->get())->toBeTrue();
    expect(DB::table('cache_locks')->value('expiration'))->toBeGreaterThan(2147483647);
    expect($other->get())->toBeFalse();
    expect($other->release())->toBeFalse();
    $this->travel(61)->seconds();
    expect($other->get())->toBeTrue();
    expect($first->release())->toBeFalse();
    expect($other->release())->toBeTrue();
});

it('stores broker hashes and enforces token replacement, expiry and deletion without accounts', function () {
    $user = new AuthAccount;
    $user->setRawAttributes(['email' => 'member@example.test']);
    $tokens = new DatabaseTokenRepository(DB::connection('pgsql'), Hash::driver(), 'password_reset_tokens', 'test-only-key', 3600, 60);
    $first = $tokens->create($user);
    expect(DB::table('password_reset_tokens')->value('token'))->not->toBe($first);
    expect($tokens->exists($user, $first))->toBeTrue();
    expect($tokens->recentlyCreatedToken($user))->toBeTrue();
    $second = $tokens->create($user);
    expect($tokens->exists($user, $first))->toBeFalse();
    expect($tokens->exists($user, $second))->toBeTrue();
    $this->travel(3601)->seconds();
    expect($tokens->exists($user, $second))->toBeFalse();
    $tokens->deleteExpired();
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
    $tokens->create($user);
    $tokens->delete($user);
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
    expect(Schema::hasTable('auth_accounts'))->toBeFalse();
});
