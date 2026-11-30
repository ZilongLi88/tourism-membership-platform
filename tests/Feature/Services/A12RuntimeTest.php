<?php

use App\Queries\Member\InboxRead;
use App\Services\NotificationService;
use App\Support\Notifications\NotificationOperations;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\A12FailureProbe;

uses()->group('a12-runtime');

function a12Process(string $command, array $arguments = [], string $mode = 'normal', ?string $at = null, array $extra = []): Process
{
    $runtime = config('database.connections.pgsql_runtime');
    $env = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'pgsql',
        'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '', 'DB_HOST' => $runtime['host'], 'DB_PORT' => (string) $runtime['port'],
        'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'],
        'SCHEMA_OWNER_ENV_FILE' => false, 'SCHEMA_OWNER_ROLE' => false,
        'DB_RUNTIME_USERNAME' => false, 'DB_RUNTIME_PASSWORD' => false,
        'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array'];
    $argv = $command === 'http'
        ? [PHP_BINARY, '-S', '127.0.0.1:'.$extra['port'], '-t', base_path('public'), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')]
        : [PHP_BINARY, base_path('tests/Support/A12RuntimeProcess.php')];
    $process = new Process($argv, base_path(), $env);
    $process->setInput(json_encode(compact('command', 'arguments', 'mode', 'at') + $extra));
    $process->setTimeout(20);
    test()->processes->append($process);
    $process->start();

    return $process;
}
function a12Wait(Closure $condition): void
{
    $deadline = microtime(true) + 10;
    do {
        if ($condition()) {
            return;
        }
        usleep(10000); // Poll an observed barrier, never sleep for assumed completion.
    } while (microtime(true) < $deadline);
    throw new RuntimeException('A12 process barrier timed out.');
}
function a12Done(Process $process, int $code = 0): string
{
    $process->wait();
    expect($process->getExitCode())->toBe($code, $process->getErrorOutput());

    return $process->getOutput();
}
function a12Produce(string $key = 'a12-source'): string
{
    $message = new NotificationMessage(new SourceReference(SourceType::Customer, test()->customer), $key, test()->customer,
        'customer.profile-updated', new JsonObject((object) ['channel' => 'in_app']));

    return (new Transactions(DB::connection()))->run(app(NotificationOperations::class)->context((string) Str::uuid()),
        fn ($scope) => app(NotificationService::class)->recordInTransaction($scope, $message))->id;
}
function a12Worker(array $options = [], ?string $at = null): Process
{
    return a12Process('queue:work', $options + ['connection' => 'database', '--queue' => 'default', '--sleep' => 0,
        '--tries' => 3, '--timeout' => 60, '--memory' => 256, '--max-time' => 15], at: $at);
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Dedicated test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'pgsql_runtime']);
    $this->processes = new ArrayObject;
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Isolated runtime fixture', 'member_status' => 'Active', 'registered_at' => '2026-01-01', 'registration_source' => 'verified']);
});
afterEach(function () {
    foreach ($this->processes as $process) {
        if ($process->isRunning()) {
            $process->stop(2, SIGTERM);
        }
    }
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('processes durable in-app work through a real worker and preserves source replay and recipient isolation', function () {
    $id = a12Produce();
    expect(a12Produce())->toBe($id);
    $started = microtime(true);
    $dispatchOutput = a12Done(a12Process('notifications:dispatch-pending', ['--limit' => '1']));
    expect($dispatchOutput)->toContain('Queued 1');
    expect(a12Done(a12Process('notifications:dispatch-pending', ['--limit' => '1'])))->toContain('Queued 0');
    $workerOutput = a12Done(a12Worker(['--stop-when-empty' => true]));
    preg_match('/SQL_COUNT:(\d+)/', $dispatchOutput, $dispatchQueries);
    preg_match('/SQL_COUNT:(\d+)/', $workerOutput, $workerQueries);
    fwrite(STDOUT, "\nA12_PROCESS_METRICS ".json_encode(['dispatch_queries' => (int) $dispatchQueries[1],
        'worker_queries' => (int) $workerQueries[1], 'dispatch_to_drain_ms' => round((microtime(true) - $started) * 1000)])."\n");
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered')
        ->and(DB::table('notifications')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1);
    expect(app(InboxRead::class)->page($this->customer, 'all', 10, 1)['items'])->toHaveCount(1);
    expect(app(InboxRead::class)->page((string) Str::uuid(), 'all', 10, 1)['items'])->toBe([]);
    a12Done(a12Worker(['--stop-when-empty' => true]));
    expect(a12Done(a12Process('notifications:dispatch-pending')))->toContain('Queued 0');
});

it('recovers a durable claim after the dispatcher fails or exits before enqueue', function (string $mode, int $exit) {
    $id = a12Produce();
    $at = now()->utc()->addSeconds(2)->toIso8601String();
    a12Done(a12Process('notifications:dispatch-pending', mode: $mode, at: $at), $exit);
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing')
        ->and(DB::table('jobs')->count())->toBe(0);
    expect(a12Done(a12Process('notifications:dispatch-pending', at: $at)))->toContain('Queued 0');
    $later = CarbonImmutable::parse($at)->addSeconds(60)->toIso8601String();
    expect(a12Done(a12Process('notifications:dispatch-pending', at: $later)))->toContain('Queued 1');
    a12Done(a12Worker(['--stop-when-empty' => true], $later));
    expect(DB::table('notifications')->where('id', $id)->value('delivery_status'))->toBe('Delivered')
        ->and(DB::table('notifications')->value('attempt_count'))->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1);
})->with([['enqueue-failure', 1], ['exit-before-enqueue', 23]]);

it('finishes an in-flight notification before graceful signal or cache restart and can restart', function (string $stop) {
    $id = a12Produce();
    a12Done(a12Process('notifications:dispatch-pending'));
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:NotificationRecord:'.$id]);
    try {
        $worker = a12Worker();
        a12Wait(function () use ($worker, $owner) {
            preg_match('/JOB_PROCESSING:(\d+)/', $worker->getOutput(), $match);

            return isset($match[1]) && $owner->table('pg_locks')->where('pid', $match[1])->where('granted', false)->exists();
        });
        if ($stop === 'signal') {
            $worker->signal(SIGTERM);
        } else {
            a12Done(a12Process('queue:restart'));
        }
        expect($worker->isRunning())->toBeTrue();
        $owner->commit();
        a12Done($worker);
        expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered');
        a12Produce('after-restart');
        a12Done(a12Process('notifications:dispatch-pending'));
        a12Done(a12Worker(['--stop-when-empty' => true]));
        expect(DB::table('notifications')->where('delivery_status', 'Delivered')->count())->toBe(2)
            ->and(DB::table('jobs')->count())->toBe(0);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }
    }
})->with(['signal', 'restart']);

it('records a synthetic failed job once using the real database worker', function () {
    A12FailureProbe::dispatch();
    $output = a12Done(a12Worker(['--stop-when-empty' => true, '--json' => true]));
    expect($output)->not->toContain('synthetic-otp-reset-password-bank-secret')
        ->and($output)->toContain('Runtime job failed; inspect sanitized logs.');
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->value('exception'))->toBe('Runtime job failed: RuntimeException');
    expect(a12Done(a12Process('queue:failed')))->toContain('default');
    expect(DB::table('notifications')->count())->toBe(0);
});

it('refuses dispatch during isolated connection loss and recovers durable work after reconnection', function () {
    a12Produce();
    // A nonexistent private socket path makes only this connection unavailable.
    expect(a12Done(a12Process('notifications:dispatch-pending', mode: 'database-unavailable'), 1))->toContain('PROCESS_FAILED');
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Pending')->and(DB::table('jobs')->count())->toBe(0);
    a12Done(a12Process('notifications:dispatch-pending'));
    a12Done(a12Worker(['--stop-when-empty' => true]));
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered');
});

it('serves real HTTP liveness with isolated runtime configuration', function () {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = a12Process('http', extra: ['port' => $port]);
    $status = null;
    a12Wait(function () use ($port, &$status) {
        $client = curl_init('http://127.0.0.1:'.$port.'/up');
        curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 200, CURLOPT_TIMEOUT_MS => 500]);
        curl_exec($client);
        $status = curl_getinfo($client, CURLINFO_HTTP_CODE);
        curl_close($client);

        return $status === 200;
    });
    expect($status)->toBe(200)->and($server->isRunning())->toBeTrue();
    $server->signal(SIGTERM);
    $server->wait();
});

it('leaves queued work durable when the worker connection is unavailable', function () {
    a12Produce();
    a12Done(a12Process('notifications:dispatch-pending'));
    // Laravel's --once worker handles the failed pop and returns zero; exit status is not delivery proof.
    a12Done(a12Process('queue:work', ['connection' => 'database', '--once' => true], 'database-unavailable'));
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(0);
    expect(DB::table('jobs')->count())->toBe(1)->and(DB::table('notifications')->value('delivery_status'))->toBe('Processing');
    a12Done(a12Worker(['--stop-when-empty' => true]));
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('notifications')->value('delivery_status'))->toBe('Delivered');
});
