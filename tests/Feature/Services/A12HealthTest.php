<?php

use App\Support\Runtime\RuntimeHealth;
use App\Support\Runtime\SchedulerProgress;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

uses()->group('a12-health');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Dedicated health test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['cache.default' => 'database', 'cache.prefix' => 'a12_runtime_', 'queue.default' => 'database',
        'queue.connections.database.connection' => 'pgsql_runtime', 'queue.failed.database' => 'pgsql_runtime',
        'cache.stores.database.connection' => 'pgsql_runtime', 'cache.stores.database.lock_connection' => 'pgsql_runtime']);
});
afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('keeps bootstrap liveness light and database readiness read only', function () {
    $this->get('/up')->assertOk();
    $at = microtime(true);
    $result = app(RuntimeHealth::class)->inspect(true);
    expect($result['status'])->toBe('healthy')->and($result['queries'])->toBe(1)
        ->and($result)->not->toHaveKey('queue');
    fwrite(STDOUT, '\nA123_READINESS_MS:'.round((microtime(true) - $at) * 1000, 2).'\n');
    $this->artisan('runtime:status', ['--json' => true, '--database-only' => true])->assertExitCode(0);
});

it('reports unknown scheduler and worker instead of inferring health from empty queues', function () {
    $result = app(RuntimeHealth::class)->inspect();
    expect($result['status'])->toBe('unknown')->and($result['worker_liveness'])->toBe('unknown')
        ->and($result['queue']['ready'])->toBe(0)->and($result['queries'])->toBe(5);
    $this->artisan('runtime:status', ['--json' => true])->assertExitCode(3);
});

it('distinguishes attempted successful failed and stale scheduler evidence and recovers', function () {
    $progress = app(SchedulerProgress::class);
    $progress->record('attempt');
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('unknown');
    $progress->record('success');
    $success = app(RuntimeHealth::class)->inspect();
    expect($success['status'])->toBe('healthy');
    $progress->record('failure');
    $failure = app(RuntimeHealth::class)->inspect();
    expect($failure['status'])->toBe('degraded')
        ->and($failure['scheduler']['last_success_epoch'])->toBe($success['scheduler']['last_success_epoch']);
    $progress->record('success');
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('healthy');
    Cache::store('database')->forget('runtime:scheduler:failure');
    Cache::store('database')->put('runtime:scheduler:success', (time() - 361) * 1_000_000, 3600);
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('degraded');
});

it('separates ready delayed valid reserved and expired reservation metrics without reading payloads', function () {
    $now = time();
    foreach ([[null, $now - 150], [null, $now + 600], [$now - 10, $now - 10], [$now - 91, $now - 91]] as [$reserved,$available]) {
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => 'secret-otp-reset-bank-fixture', 'attempts' => 0,
            'reserved_at' => $reserved, 'available_at' => $available, 'created_at' => $now - 200]);
    }
    app(SchedulerProgress::class)->record('success');
    $result = app(RuntimeHealth::class)->inspect();
    expect($result['queue'])->toMatchArray(['ready' => 1, 'delayed' => 1, 'reserved' => 2, 'reservation_expired' => 1])
        ->and($result['status'])->toBe('degraded')->and(json_encode($result))->not->toContain('secret-otp-reset-bank-fixture');
    $this->artisan('runtime:status', ['--json' => true])->assertExitCode(1);
});

it('does not call a valid reservation or delayed job unhealthy', function () {
    app(SchedulerProgress::class)->record('success');
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => 'private', 'attempts' => 0,
        'reserved_at' => time(), 'available_at' => time() - 1, 'created_at' => time() - 1]);
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('healthy');
});

it('reports aggregate outbox leases retry age and exhaustion without exposing source evidence', function () {
    $customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $customer, 'display_name' => 'Private fixture', 'member_status' => 'Active', 'registered_at' => '2026-01-01', 'registration_source' => 'verified']);
    foreach ([['Pending', 0, null], ['Processing', 1, 60], ['Processing', 1, -60], ['Failed', 5, null], ['Delivered', 1, null]] as [$status,$attempts,$lease]) {
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'source_type' => 'Customer', 'source_id' => $customer, 'source_key' => (string) Str::uuid(),
            'recipient_customer_id' => $customer, 'notification_type' => 'customer.profile-updated',
            'payload' => json_encode(['channel' => 'in_app', 'secret' => 'synthetic-private-outbox']),
            'created_at' => now()->subMinutes(4), 'delivery_status' => $status, 'attempt_count' => $attempts,
            'locked_at' => $lease === null ? null : now()->subMinutes(2),
            'lease_expires_at' => $lease === null ? null : now()->addSeconds($lease),
            'claim_token' => $lease === null ? null : (string) Str::uuid(),
            'last_error' => $status === 'Failed' ? 'private-failure' : null, 'delivered_at' => $status === 'Delivered' ? now() : null]);
    }
    app(SchedulerProgress::class)->record('success');
    $result = app(RuntimeHealth::class)->inspect();
    expect($result['outbox'])->toMatchArray(['retryable' => 1, 'valid_claim' => 1, 'expired_recoverable_claim' => 1, 'exhausted' => 1, 'delivered' => 1])
        ->and($result['status'])->toBe('degraded')->and(json_encode($result))->not->toContain('synthetic-private-outbox', 'private-failure', $customer);
});

it('retains historical failed job incidents independently from current observed health', function () {
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => 'synthetic-private-job', 'exception' => 'synthetic-private-error', 'failed_at' => now()]);
    app(SchedulerProgress::class)->record('success');
    $result = app(RuntimeHealth::class)->inspect();
    expect($result['status'])->toBe('healthy')->and($result['historical_failed_jobs'])->toBe(1)
        ->and(json_encode($result))->not->toContain('synthetic-private');
});

it('does not delete expired cache observations or mutate business records on repeated diagnostics', function () {
    DB::table('cache')->insert(['key' => 'a12_runtime_runtime:scheduler:success', 'value' => 'i:1;', 'expiration' => time() - 1]);
    $before = DB::table('cache')->get()->toJson();
    $result = app(RuntimeHealth::class)->inspect();
    app(RuntimeHealth::class)->inspect();
    expect(DB::table('cache')->get()->toJson())->toBe($before)->and(DB::table('audit_logs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
    fwrite(STDOUT, '\nA123_HEALTH:'.json_encode(['ms' => $result['elapsed_ms'], 'queries' => $result['queries']]).'\n');
});

it('sanitizes unavailable database output and returns a meaningful exit code', function () {
    config(['database.connections.pgsql_runtime.host' => sys_get_temp_dir().'/a123-missing-synthetic-secret']);
    DB::purge('pgsql_runtime');
    $result = app(RuntimeHealth::class)->inspect(true);
    expect($result['status'])->toBe('unavailable')->and(json_encode($result))->not->toContain('synthetic-secret', 'SQLSTATE', 'password');
    $this->artisan('runtime:status', ['--json' => true, '--database-only' => true])->assertExitCode(2);
});

it('redacts raw runtime exception messages from logs console and failed-job evidence', function () {
    $secret = 'synthetic-password-OTP-reset-cookie-bank-api-key';
    $error = new RuntimeException($secret);
    Log::spy();
    app(ExceptionHandler::class)->report($error);
    Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === 'Runtime operation failed.'
        && ! str_contains(json_encode($context), $secret))->once();
    $output = new BufferedOutput;
    app(ExceptionHandler::class)->renderForConsole($output, $error);
    expect($output->fetch())->not->toContain($secret);
    $id = (string) Str::uuid();
    app('queue.failer')->log('database', 'default', json_encode(['uuid' => $id, 'data' => ['command' => 'opaque-retry-envelope']]), $error);
    expect(DB::table('failed_jobs')->value('exception'))->toBe('Runtime job failed: RuntimeException')
        ->and(DB::table('failed_jobs')->value('payload'))->toContain('opaque-retry-envelope');
});

it('observes actual scheduled child success failure and recovery separately from parent exit', function () {
    $runtime = config('database.connections.pgsql_runtime');
    $run = function (string $mode) use ($runtime): string {
        $process = new Process([PHP_BINARY, base_path('tests/Support/A12RuntimeProcess.php')], base_path(), [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_DATABASE' => 'tourism_platform_test',
            'DB_HOST' => $runtime['host'], 'DB_PORT' => (string) $runtime['port'], 'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'],
            'DB_RUNTIME_USERNAME' => false, 'DB_RUNTIME_PASSWORD' => false, 'SCHEMA_OWNER_ENV_FILE' => false,
            'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'pgsql', 'DB_CACHE_CONNECTION' => 'pgsql', 'DB_CACHE_LOCK_CONNECTION' => 'pgsql',
            'CACHE_STORE' => 'database', 'CACHE_PREFIX' => 'a12_runtime_', 'LOG_CHANNEL' => 'stderr',
        ]);
        $process->setInput(json_encode(['command' => 'schedule:run', 'mode' => $mode]));
        $process->setTimeout(15);
        $process->run();
        expect($process->getExitCode())->toBe(0);

        return $process->getOutput().$process->getErrorOutput();
    };
    expect($run('normal'))->toContain('SCHEDULED_EXIT:0');
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('healthy');
    expect($run('scheduled-database-unavailable'))->toContain('SCHEDULED_EXIT:1', 'In-app outbox dispatch failed.');
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('degraded');
    expect($run('normal'))->toContain('SCHEDULED_EXIT:0');
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('healthy');
});

it('rejects diagnostics for another configured queue database rather than reporting misleading health', function () {
    config(['queue.connections.database.connection' => 'pgsql']);
    expect(app(RuntimeHealth::class)->inspect()['status'])->toBe('unavailable');
});
