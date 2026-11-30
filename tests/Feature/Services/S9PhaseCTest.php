<?php

use App\Enums\AuditActorKind;
use App\Jobs\DeliverNotificationJob;
use App\Services\NotificationService;
use App\Support\Notifications\AuthorizedEmail;
use App\Support\Notifications\ExternalEmailAuthority;
use App\Support\Notifications\NotificationOperations;
use App\Support\Notifications\NotificationRenderer;
use App\Support\Notifications\ProcessingFailure;
use App\Support\Notifications\ProcessingLifecycle;
use App\Support\Notifications\RecoveryDispatcher;
use App\Support\Notifications\ResendNotificationTransport;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Resend\Client;
use Resend\Contracts\Transporter;
use Resend\ValueObjects\Transporter\Payload;
use Symfony\Component\Process\Process;

uses()->group('services', 's9-phase-c');

final class S9CClock implements Clock
{
    public string $at = '2026-10-01T01:00:00Z';

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->at);
    }
}
function s9cRead(string $customer, string $account, ?string $key = null): OperationContext
{
    return new OperationContext($key ?? (string) Str::uuid(), new ActorContext(AuditActorKind::System, initiatingCustomerId: $customer, initiatingAccountId: $account),
        's9-in-app-v1', new JsonObject((object) []), test()->clock);
}
function s9cProduce(?string $occurrence = null): string
{
    $message = new NotificationMessage(new SourceReference(SourceType::Customer, test()->customer), $occurrence ?? (string) Str::uuid(), test()->customer,
        'customer.profile-updated', new JsonObject((object) ['channel' => 'in_app']));

    return (new Transactions(DB::connection()))->run(test()->operations->context((string) Str::uuid()), fn ($scope) => test()->service->recordInTransaction($scope, $message))->id;
}
function s9cQueuedJob(): DeliverNotificationJob
{
    $payload = json_decode(DB::table('jobs')->orderBy('id', 'desc')->value('payload'));

    return unserialize($payload->data->command, ['allowed_classes' => [DeliverNotificationJob::class]]);
}
function s9cRun(DeliverNotificationJob $job): void
{
    $job->handle(app(ProcessingLifecycle::class), test()->operations, app(ExternalEmailAuthority::class), new NotificationRenderer);
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S9C requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'pgsql_runtime', 'queue.connections.database.retry_after' => 90,
        'cache.stores.database.connection' => 'pgsql_runtime', 'cache.stores.database.lock_connection' => 'pgsql_runtime',
        'notification-processing.max_attempts' => 5, 'notification-processing.lease_seconds' => 60, 'notification-processing.batch_size' => 100,
        'services.resend.key' => 'synthetic-phase-c-secret', 'mail.from.address' => 'sender@example.test']);
    Mail::fake();
    Http::preventStrayRequests();
    Log::spy();
    $this->clock = new S9CClock;
    app()->instance(Clock::class, $this->clock);
    $this->operations = new NotificationOperations($this->clock);
    $this->service = app(NotificationService::class);
    $this->dispatcher = app(RecoveryDispatcher::class);
    $this->customer = (string) Str::uuid();
    $this->account = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Recipient', 'email' => 'optional@example.test', 'member_status' => 'Active', 'registered_at' => '2026-01-01', 'registration_source' => 'verified']);
    DB::table('auth_accounts')->insert(['id' => $this->account, 'customer_id' => $this->customer, 'password' => 'hash']);
});
afterEach(function () {
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Http::assertNothingSent();
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('processes a committed producer event through the real database queue without email lookup or external rendering authority', function (bool $hasEmail, bool $changeEmail, bool $failFirst) {
    if (! $hasEmail) {
        DB::table('customers')->where('id', $this->customer)->update(['email' => null]);
    }
    $id = s9cProduce('stable-event');
    expect(s9cProduce('stable-event'))->toBe($id)->and(DB::table('notifications')->count())->toBe(1);
    if ($changeEmail) {
        DB::table('customers')->where('id', $this->customer)->update(['email' => 'changed-family@example.test']);
    }
    $authority = Mockery::mock(ExternalEmailAuthority::class);
    $authority->shouldNotReceive('authorize');
    app()->instance(ExternalEmailAuthority::class, $authority);
    $transportResolutions = 0;
    app()->bind(ResendNotificationTransport::class, function () use (&$transportResolutions) {
        $transportResolutions++;
        throw new RuntimeException('Forbidden transport path');
    });
    $customerQueries = [];
    $watch = true;
    DB::listen(function (QueryExecuted $query) use (&$customerQueries, &$watch) {
        if ($watch && str_contains(strtolower($query->sql), 'customers')) {
            $customerQueries[] = $query->sql;
        }
    });
    expect($this->dispatcher->dispatch())->toBe(1)->and(DB::connection()->transactionLevel())->toBe(0);
    $job = s9cQueuedJob();
    expect(DB::connection('pgsql')->table('notifications')->where('id', $id)->value('delivery_status'))->toBe('Processing');
    if ($failFirst) {
        $token = DB::table('notifications')->where('id', $id)->value('claim_token');
        $op = $this->operations->context('integration-failure');
        $this->service->recordFailure($op, $id, $token, ProcessingFailure::ProcessingFailed);
        $this->service->recordFailure($op, $id, $token, ProcessingFailure::ProcessingFailed);
        expect($this->dispatcher->dispatch())->toBe(1);
        // Drain the obsolete first claim and then the recovered current claim.
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1])->assertExitCode(0);
    }
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1])->assertExitCode(0);
    s9cRun($job);
    expect($this->dispatcher->dispatch())->toBe(0)->and($transportResolutions)->toBe(0)->and($customerQueries)->toBe([]);
    $watch = false;
    $row = DB::table('notifications')->where('id', $id)->first();
    expect($row->delivery_status)->toBe('Delivered')->and($row->read_at)->toBeNull()->and(json_decode($row->payload)->channel)->toBe('in_app')
        ->and($row->attempt_count)->toBe($failFirst ? 2 : 1)->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1);
    $read = $this->service->markRead(s9cRead($this->customer, $this->account), $id);
    $this->clock->at = '2026-10-02T01:00Z';
    expect($this->service->markRead(s9cRead($this->customer, $this->account), $id)->read_at)->toBe($read->read_at)
        ->and(DB::table('audit_logs')->where('action', 'notification.read')->count())->toBe(1);
    expect(DB::table('audit_logs')->get()->toJson())->not->toContain('synthetic-phase-c-secret', 'optional@example.test', 'changed-family@example.test');
    Log::shouldNotHaveReceived('error');
})->with([[false, false, false], [true, false, false], [true, true, false], [true, true, true]]);

it('keeps in-app producer rollback invisible to the dispatcher and preserves caller transaction ownership', function () {
    expect(fn () => (new Transactions(DB::connection()))->run($this->operations->context('rollback'), function ($scope) {
        DB::table('customers')->where('id', $this->customer)->update(['display_name' => 'Rolled back']);
        $this->service->recordInTransaction($scope, new NotificationMessage(new SourceReference(SourceType::Customer, $this->customer), 'rolled-back', $this->customer,
            'customer.profile-updated', new JsonObject((object) ['channel' => 'in_app'])));
        expect(DB::connection()->transactionLevel())->toBe(1);
        expect(DB::connection('pgsql')->table('notifications')->count())->toBe(0);
        throw new RuntimeException('caller failure');
    }))->toThrow(RuntimeException::class, 'caller failure');
    expect(DB::table('customers')->value('display_name'))->toBe('Recipient')->and($this->dispatcher->dispatch())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('jobs')->count())->toBe(0);
});

it('exhausts the configured retry budget through committed failures without reviving work or duplicating evidence', function () {
    $id = s9cProduce();
    $budget = config('notification-processing.max_attempts');
    for ($attempt = 1; $attempt <= $budget; $attempt++) {
        expect($this->dispatcher->dispatch())->toBe(1);
        $job = s9cQueuedJob();
        $token = DB::table('notifications')->where('id', $id)->value('claim_token');
        $op = $this->operations->context('failure:'.$job->claimOperationKey);
        $result = $this->service->recordFailure($op, $id, $token, ProcessingFailure::ProcessingFailed);
        expect($this->service->recordFailure($op, $id, $token, ProcessingFailure::ProcessingFailed))->toEqual($result);
        s9cRun($job);
        expect(DB::table('notifications')->value('attempt_count'))->toBe($attempt)->and(DB::table('notifications')->value('delivery_status'))->toBe('Failed');
    }
    $this->clock->at = '2026-11-01T01:00Z';
    expect($this->dispatcher->dispatch())->toBe(0)->and($this->service->deliveryCandidates($this->operations->context('scan')))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'notification.failed')->count())->toBe($budget)
        ->and(DB::table('audit_logs')->where('action', 'notification.claimed')->count())->toBe($budget)
        ->and(DB::table('notifications')->count())->toBe(1)->and(DB::table('notifications')->value('last_error'))->toBe('processing_failed');
    // Artisan runs inside Pest: allow worker headroom above the suite's existing heap.
    // Keep a finite limit and require a successful drain, not a memory-limit exit.
    $workerMemory = (int) ceil(memory_get_usage(true) / 1024 / 1024) + 128;
    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--memory' => $workerMemory])->assertExitCode(0);
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe($budget * 2)
        ->and(DB::table('notifications')->count())->toBe(1)
        ->and(DB::table('notifications')->value('delivery_status'))->toBe('Failed')
        ->and(DB::table('notifications')->value('attempt_count'))->toBe($budget)
        ->and(DB::table('notifications')->value('last_error'))->toBe('processing_failed');
});

it('keeps recipient read authority independent across pending failed and delivered processing states', function (string $state) {
    $id = s9cProduce();
    if ($state !== 'Pending') {
        $this->dispatcher->dispatch();
        $job = s9cQueuedJob();
        if ($state === 'Failed') {
            $this->service->recordFailure($this->operations->context('failure'), $id, DB::table('notifications')->value('claim_token'), ProcessingFailure::ProcessingFailed);
        } else {
            s9cRun($job);
        }
    }
    $other = (string) Str::uuid();
    $account = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $other, 'display_name' => 'Other']);
    DB::table('auth_accounts')->insert(['id' => $account, 'customer_id' => $other, 'password' => 'hash']);
    expect(fn () => $this->service->markRead(s9cRead($other, $account), $id))->toThrow(ApplicationError::class, 'forbidden');
    $before = DB::table('notifications')->where('id', $id)->first();
    $read = $this->service->markRead(s9cRead($this->customer, $this->account), $id);
    $this->clock->at = '2026-10-02T01:00Z';
    expect($this->service->markRead(s9cRead($this->customer, $this->account), $id)->read_at)->toBe($read->read_at);
    $after = DB::table('notifications')->where('id', $id)->first();
    expect($after->delivery_status)->toBe($state)->and($after->attempt_count)->toBe($before->attempt_count)
        ->and($after->delivered_at)->toBe($before->delivered_at)->and($after->payload)->toBe($before->payload)
        ->and(DB::table('audit_logs')->where('action', 'notification.read')->count())->toBe(1);
})->with(['Pending', 'Failed', 'Delivered']);

it('does not let rendered data credentials queue state or a forged external intent create production authorization', function () {
    $id = s9cProduce();
    $rendered = (new NotificationRenderer)->render(new AuthorizedEmail($id, 'synthetic-only', 'explicit@example.test', '内容', '仅用于适配器测试'));
    expect(fn () => app(ResendNotificationTransport::class)->send($rendered))->toThrow(ApplicationError::class, 'notification_policy_disabled');
    $this->dispatcher->dispatch();
    expect(fn () => app(ExternalEmailAuthority::class)->authorize($id))->toThrow(ApplicationError::class, 'notification_policy_disabled');
    s9cRun(s9cQueuedJob());
    expect(fn () => app(ResendNotificationTransport::class)->send($rendered))->toThrow(ApplicationError::class, 'notification_policy_disabled');
    expect(DB::table('notifications')->value('payload'))->toBe('{"channel": "in_app"}');
    $external = (string) Str::uuid();
    DB::table('notifications')->insert(['id' => $external, 'source_type' => 'Customer', 'source_id' => $this->customer, 'source_key' => 'external-test',
        'recipient_customer_id' => $this->customer, 'notification_type' => 'customer.profile-updated', 'payload' => '{"channel":"email"}',
        'created_at' => $this->clock->now(), 'delivery_status' => 'Pending', 'attempt_count' => 0]);
    expect($this->dispatcher->dispatch())->toBe(0);
    expect(fn () => $this->service->claim($this->operations->context('external'), $external))->toThrow(ApplicationError::class, 'notification_policy_disabled');
    expect(DB::table('notifications')->where('id', $external)->value('attempt_count'))->toBe(0);
});

function s9cWorker(array $input): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/S9NotificationWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
    $process->setInput(json_encode($input));
    $process->setTimeout(20);
    $process->start();
    $owner = DB::connection('pgsql');
    $deadline = microtime(true) + 10;
    do {
        $pid = json_decode(explode("\n", $process->getOutput())[0])->pid ?? null;
        if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
            return $process;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    $process->stop();
    throw new RuntimeException('Read/failure worker missed barrier: '.$process->getOutput().$process->getErrorOutput());
}
it('preserves independent read and failure evidence in both concurrent lock orders', function (bool $readFirst) {
    $id = s9cProduce();
    $claim = $this->service->claim($this->operations->context('claim'), $id);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:NotificationRecord:'.$id]);
    $base = ['notification' => $id, 'customer' => $this->customer, 'account' => $this->account, 'token' => $claim->claim_token, 'at' => $this->clock->at];
    $workers = [];
    try {
        foreach ($readFirst ? ['read', 'fail'] : ['fail', 'read'] as $mode) {
            $workers[] = s9cWorker($base + ['mode' => $mode, 'operation' => (string) Str::uuid()]);
        }
        $owner->commit();
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            expect(json_decode(explode("\n", trim($worker->getOutput()))[1]))->not->toBeNull();
        }
        $row = DB::table('notifications')->where('id', $id)->first();
        expect($row->delivery_status)->toBe('Failed')->and($row->read_at)->not->toBeNull()->and($row->attempt_count)->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'notification.failed')->count())->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'notification.read')->count())->toBe(1);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
})->with([true, false]);

it('keeps synthetic external failure diagnostics out of logs and persisted business evidence', function () {
    $input = new AuthorizedEmail((string) Str::uuid(), 'adapter-test-only', 'explicit@example.test', '内容', '测试');
    $authority = new class($input) implements ExternalEmailAuthority
    {
        public function __construct(private AuthorizedEmail $input) {}

        public function authorize(string $notificationId): AuthorizedEmail
        {
            return $this->input;
        }
    };
    $provider = new class implements Transporter
    {
        public int $calls = 0;

        public function request(Payload $payload): array
        {
            $this->calls++;
            throw new RuntimeException('Authorization: Bearer synthetic-phase-c-secret; private provider payload');
        }
    };
    $adapter = new ResendNotificationTransport(new Client($provider), $authority, 'sender@example.test');
    $failure = $adapter->send((new NotificationRenderer)->render($input));
    expect($failure)->toBe(ProcessingFailure::ProcessingFailed)->and(json_encode($failure))->toBe('"processing_failed"')
        ->and($provider->calls)->toBe(1)->and(DB::table('notifications')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
    foreach (['error', 'warning', 'debug', 'info', 'log'] as $method) {
        Log::shouldNotHaveReceived($method);
    }
});
