<?php

use App\Queries\Member\InboxRead;
use App\Services\NotificationService;
use App\Support\Notifications\DisabledCustomerEmail;
use App\Support\Notifications\ExternalEmailAuthority;
use App\Support\Notifications\NotificationOperations;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('a12-scheduler');

function a122Process(string $command, array $arguments = [], string $mode = 'normal', ?string $at = null, bool $immediate = false): Process
{
    $runtime = config('database.connections.pgsql_runtime');
    $env = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'pgsql',
        'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '', 'DB_HOST' => $runtime['host'], 'DB_PORT' => (string) $runtime['port'],
        'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'],
        'SCHEMA_OWNER_ENV_FILE' => false, 'SCHEMA_OWNER_ROLE' => false, 'DB_RUNTIME_USERNAME' => false, 'DB_RUNTIME_PASSWORD' => false,
        'DB_QUEUE_CONNECTION' => 'pgsql', 'DB_CACHE_CONNECTION' => 'pgsql', 'DB_CACHE_LOCK_CONNECTION' => 'pgsql',
        'CACHE_PREFIX' => 'a12_runtime_', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'DB_QUEUE' => 'default',
        'MAIL_MAILER' => 'array', 'NOTIFICATION_MAX_ATTEMPTS' => '5', 'NOTIFICATION_LEASE_SECONDS' => '60', 'NOTIFICATION_BATCH_SIZE' => '100'];
    $process = new Process([PHP_BINARY, base_path('tests/Support/A12RuntimeProcess.php')], base_path(), $env);
    $process->setInput(json_encode(compact('command', 'arguments', 'mode', 'at') + ['schedulerImmediateTick' => $immediate]));
    $process->setTimeout(20);
    test()->schedulerProcesses->append($process);
    $process->start();

    return $process;
}
function a122Done(Process $process, int $code = 0): string
{
    $process->wait();
    expect($process->getExitCode())->toBe($code, $process->getErrorOutput());

    return $process->getOutput();
}
function a122Wait(Closure $condition): void
{
    $deadline = microtime(true) + 10;
    do {
        if ($condition()) {
            return;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Scheduler process barrier timed out.');
}
function a122Produce(?string $at = null): string
{
    $clock = new class($at) implements Clock
    {
        public function __construct(private ?string $at) {}

        public function now(): CarbonImmutable
        {
            return $this->at === null ? CarbonImmutable::now('UTC') : CarbonImmutable::parse($this->at);
        }
    };
    $message = new NotificationMessage(new SourceReference(SourceType::Customer, test()->customer), (string) Str::uuid(), test()->customer,
        'customer.profile-updated', new JsonObject((object) ['channel' => 'in_app']));

    return (new Transactions(DB::connection()))->run((new NotificationOperations($clock))->context((string) Str::uuid()),
        fn ($scope) => app(NotificationService::class)->recordInTransaction($scope, $message))->id;
}
function a122Drain(): string
{
    return a122Done(a122Process('queue:work', ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true,
        '--sleep' => 0, '--timeout' => 60, '--memory' => 256, '--max-time' => 15]));
}
function a122Measure(string $name, Closure $run): string
{
    $at = microtime(true);
    $output = $run();
    preg_match('/SQL_COUNT:(\d+)/', $output, $queries);
    fwrite(STDOUT, "\nA122_METRIC ".json_encode(['case' => $name, 'process_ms' => round((microtime(true) - $at) * 1000),
        'parent_queries' => isset($queries[1]) ? (int) $queries[1] : null])."\n");

    return $output;
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Dedicated scheduler test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['cache.default' => 'database', 'cache.prefix' => 'a12_runtime_',
        'cache.stores.database.connection' => 'pgsql_runtime', 'cache.stores.database.lock_connection' => 'pgsql_runtime']);
    $this->schedulerProcesses = new ArrayObject;
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Scheduler fixture', 'member_status' => 'Active',
        'registered_at' => '2026-01-01', 'registration_source' => 'verified']);
});
afterEach(function () {
    foreach ($this->schedulerProcesses as $process) {
        if ($process->isRunning()) {
            $process->stop(3, SIGTERM);
        }
    }
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('registers only bounded UTC outbox dispatch with shared overlap exclusion and no cleanup or business maintenance', function () {
    $events = app(Schedule::class)->events();
    expect($events)->toHaveCount(1);
    $event = $events[0];
    expect($event->command)->toContain('notifications:dispatch-pending', '--limit=10')
        ->and($event->expression)->toBe('* * * * *')->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(5)
        ->and($event->releaseOnTerminationSignals)->toBeFalse()->and($event->runInBackground)->toBeFalse()
        ->and($event->mutex->store)->toBe('database')
        ->and(app(ExternalEmailAuthority::class))->toBeInstanceOf(DisabledCustomerEmail::class);
    expect(a122Done(a122Process('schedule:list')))->toContain('notifications:dispatch-pending');
});

it('runs empty and one-event schedules repeatedly without duplicating a recipient-visible outcome', function () {
    $empty = a122Measure('empty-schedule', fn () => a122Done(a122Process('schedule:run')));
    expect($empty)->toContain('SCHEDULED_EXIT:0')->and(DB::table('audit_logs')->count())->toBe(0);
    a122Produce();
    expect(a122Measure('one-event-schedule', fn () => a122Done(a122Process('schedule:run'))))->toContain('SCHEDULED_EXIT:0');
    expect(DB::table('jobs')->count())->toBe(1)->and(DB::table('notifications')->value('delivery_status'))->toBe('Processing');
    a122Done(a122Process('schedule:run'));
    expect(DB::table('jobs')->count())->toBe(1)->and(DB::table('notifications')->value('attempt_count'))->toBe(1);
    a122Measure('worker-drain', fn () => a122Drain());
    $audits = DB::table('audit_logs')->count();
    a122Done(a122Process('schedule:run'));
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered')
        ->and(DB::table('audit_logs')->count())->toBe($audits)
        ->and(app(InboxRead::class)->page($this->customer, 'all', 10, 1)['items'])->toHaveCount(1)
        ->and(DB::table('notifications')->count())->toBe(1);
});

it('excludes an overlapping scheduler while the authoritative dispatch is blocked at a source lock', function () {
    $id = a122Produce();
    $owner = DB::connection('pgsql');
    $event = app(Schedule::class)->events()[0];
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:NotificationRecord:'.$id]);
    try {
        $first = a122Process('schedule:run');
        // Framework mutex->exists() briefly acquires a lock; polling it can make the real
        // scheduler skip its run. Observe persisted ownership without competing for it.
        a122Wait(fn () => DB::table('cache_locks')->where('key', 'a12_runtime_'.$event->mutexName())
            ->where('expiration', '>', time())->exists());
        $second = a122Done(a122Process('schedule:run'));
        expect($second)->not->toContain('SCHEDULED_EXIT:')
            ->and(DB::table('jobs')->count())->toBe(0)->and($first->isRunning())->toBeTrue();
        $owner->commit();
        expect(a122Done($first))->toContain('SCHEDULED_EXIT:0');
        expect($event->mutex->exists($event))->toBeFalse()->and(DB::table('jobs')->count())->toBe(1);
        a122Drain();
        expect(DB::table('audit_logs')->where('action', 'notification.claimed')->count())->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }
    }
});

it('recovers abandoned claims and delayed queued jobs through later scheduled dispatch', function (bool $enqueue) {
    $past = CarbonImmutable::now('UTC')->subMinutes(2)->toIso8601String();
    a122Produce($past);
    a122Done(a122Process('notifications:dispatch-pending', mode: $enqueue ? 'normal' : 'exit-before-enqueue', at: $past), $enqueue ? 0 : 23);
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing')
        ->and(DB::table('jobs')->count())->toBe($enqueue ? 1 : 0);
    a122Measure($enqueue ? 'backlog-recovery' : 'missed-enqueue-recovery', fn () => a122Done(a122Process('schedule:run')));
    expect(DB::table('notifications')->value('attempt_count'))->toBe(2)
        ->and(DB::table('jobs')->count())->toBe($enqueue ? 2 : 1);
    a122Drain();
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered')
        ->and(DB::table('notifications')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1);
})->with([false, true]);

it('reports a failed scheduled child without false delivery and retries after dependency recovery', function () {
    a122Produce();
    // Laravel schedule:run reports the failed task but can itself return zero.
    $failed = a122Process('schedule:run', mode: 'scheduled-database-unavailable');
    expect(a122Done($failed))->toContain('SCHEDULED_EXIT:1');
    expect($failed->getErrorOutput())->toContain('In-app outbox dispatch failed.');
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Pending')->and(DB::table('jobs')->count())->toBe(0);
    $event = app(Schedule::class)->events()[0];
    expect($event->mutex->exists($event))->toBeFalse();
    a122Done(a122Process('schedule:run'));
    a122Drain();
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered');
});

it('recovers an expired scheduler mutex without deleting outbox or audit evidence', function () {
    a122Produce();
    $event = app(Schedule::class)->events()[0];
    expect($event->mutex->create($event))->toBeTrue();
    expect(a122Done(a122Process('schedule:run')))->not->toContain('SCHEDULED_EXIT:');
    // Technical test fixture models a dead scheduler's stale cache lease, not a recovery SQL procedure.
    DB::table('cache_locks')->where('key', 'a12_runtime_'.$event->mutexName())->update(['expiration' => time() - 1]);
    expect(a122Done(a122Process('schedule:run')))->toContain('SCHEDULED_EXIT:0');
    a122Drain();
    expect(DB::table('notifications')->count())->toBe(1)->and(DB::table('notifications')->value('delivery_status'))->toBe('Delivered');
});

it('starts stops and restarts schedule work around real dispatch and a separate worker', function () {
    $worker = a122Process('queue:work', ['connection' => 'database', '--sleep' => 1, '--memory' => 256, '--timeout' => 60, '--max-time' => 15]);
    a122Wait(fn () => str_contains($worker->getOutput(), 'WORKER_READY'));
    foreach ([1, 2] as $expected) {
        a122Produce();
        // Framework clock starts at the minute boundary in this process only; child domain clocks remain real UTC.
        $scheduler = a122Process('schedule:work', immediate: true);
        a122Wait(fn () => DB::table('notifications')->where('delivery_status', 'Delivered')->count() === $expected);
        $scheduler->signal(SIGTERM);
        a122Done($scheduler);
    }
    $worker->signal(SIGTERM);
    a122Done($worker);
    expect(DB::table('notifications')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('rejects an expired database session without any scheduled cleanup deleting it', function () {
    $id = Str::random(40);
    DB::table('sessions')->insert(['id' => $id, 'payload' => base64_encode('expired-session-fixture'), 'last_activity' => time() - 7300]);
    $handler = new DatabaseSessionHandler(DB::connection(), 'sessions', 120);
    expect($handler->read($id))->toBe('')->and(DB::table('sessions')->where('id', $id)->exists())->toBeTrue();
    a122Done(a122Process('schedule:run'));
    expect(DB::table('sessions')->where('id', $id)->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->count())->toBe(0);
});
