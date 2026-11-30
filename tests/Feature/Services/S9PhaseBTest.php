<?php

use App\Jobs\DeliverNotificationJob;
use App\Services\NotificationService;
use App\Support\Notifications\AuthorizedEmail;
use App\Support\Notifications\DisabledCustomerEmail;
use App\Support\Notifications\ExternalEmailAuthority;
use App\Support\Notifications\NotificationOperations;
use App\Support\Notifications\NotificationRenderer;
use App\Support\Notifications\ProcessingFailure;
use App\Support\Notifications\ProcessingLifecycle;
use App\Support\Notifications\RecoveryDispatcher;
use App\Support\Notifications\RenderedEmail;
use App\Support\Notifications\ResendNotificationTransport;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Resend\Client;
use Resend\Contracts\Transporter;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;
use Resend\ValueObjects\Transporter\Payload;
use Symfony\Component\Process\Process;

uses()->group('services', 's9-phase-b');

final class S9BClock implements Clock
{
    public string $at = '2026-10-01T01:00:00Z';

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->at);
    }
}
final class S9BFakeResend implements Transporter
{
    public array $requests = [];

    public bool $fail = false;

    public function request(Payload $payload): array
    {
        $this->requests[] = $payload->toRequest(BaseUri::from('api.resend.com'), new Headers([]));
        if ($this->fail) {
            throw new RuntimeException('secret-provider-payload');
        }

        return ['id' => 'fake-provider-id'];
    }
}
function s9bNotice(array $values = []): string
{
    $id = (string) Str::uuid();
    DB::table('notifications')->insert(array_replace(['id' => $id, 'source_type' => 'Customer', 'source_id' => test()->customer,
        'source_key' => 'Customer:'.test()->customer.':'.$id, 'recipient_customer_id' => test()->customer, 'notification_type' => 'activity.created',
        'payload' => '{"channel":"in_app"}', 'created_at' => '2026-09-30', 'delivery_status' => 'Pending', 'attempt_count' => 0], $values));

    return $id;
}
function s9bAuthority(AuthorizedEmail $input): ExternalEmailAuthority
{
    return new class($input) implements ExternalEmailAuthority
    {
        public function __construct(private AuthorizedEmail $input) {}

        public function authorize(string $notificationId): AuthorizedEmail
        {
            if ($notificationId !== $this->input->notificationId) {
                throw new ApplicationError('notification_policy_disabled');
            }

            return $this->input;
        }
    };
}
function s9bInput(array $changes = []): AuthorizedEmail
{
    return new AuthorizedEmail(...array_replace(['notificationId' => (string) Str::uuid(), 'authorizationReference' => 'synthetic-test-only',
        'recipient' => 'explicit@example.test', 'subject' => ' 已授权内容 ', 'text' => "旅行 <记录>\r\n第二行"], $changes));
}
function s9bJob(): DeliverNotificationJob
{
    test()->dispatcher->dispatch();

    return Bus::dispatched(DeliverNotificationJob::class)->last();
}
function s9bRun(DeliverNotificationJob $job): void
{
    $job->handle(app(ProcessingLifecycle::class), test()->operations, app(ExternalEmailAuthority::class), new NotificationRenderer);
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S9B requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['notification-processing.max_attempts' => 2, 'notification-processing.lease_seconds' => 60, 'notification-processing.batch_size' => 2,
        'queue.connections.database.retry_after' => 90, 'cache.stores.database.connection' => 'pgsql_runtime', 'cache.stores.database.lock_connection' => 'pgsql_runtime']);
    Mail::fake();
    Http::preventStrayRequests();
    Bus::fake();
    $this->clock = new S9BClock;
    $this->operations = new NotificationOperations($this->clock);
    app()->instance(Clock::class, $this->clock);
    $this->service = app(NotificationService::class);
    $this->dispatcher = new RecoveryDispatcher($this->service, $this->operations, Bus::getFacadeRoot());
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Recipient', 'email' => 'optional@example.test']);
});
afterEach(function () {
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Http::assertNothingSent();
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('renders explicit content without selecting destinations or mutating the authorization', function () {
    $input = s9bInput();
    $rendered = (new NotificationRenderer)->render($input);
    expect($rendered->authority)->toBe($input)->and($rendered->subject)->toBe('已授权内容')
        ->and($rendered->text)->toBe("旅行 <记录>\n第二行")->and($rendered->html)->toContain('&lt;记录&gt;')
        ->and($input->recipient)->toBe('explicit@example.test')->and(DB::table('notifications')->count())->toBe(0);
});
it('refuses invalid explicit rendering input', function (array $changes) {
    expect(fn () => (new NotificationRenderer)->render(s9bInput($changes)))
        ->toThrow(ApplicationError::class, 'notification_invalid_authorized_content');
})->with([
    [['notificationId' => 'not-a-uuid']], [['authorizationReference' => '']], [['recipient' => '']],
    [['subject' => "Header\r\nInjection"]], [['text' => '']], [['subject' => '']],
]);
it('sends exactly one fake provider request using only explicitly authorized content', function () {
    $fake = new S9BFakeResend;
    $input = s9bInput();
    $adapter = new ResendNotificationTransport(new Client($fake), s9bAuthority($input), 'sender@example.test');
    expect($adapter->send((new NotificationRenderer)->render($input)))->toBeNull()->and($fake->requests)->toHaveCount(1);
    $request = $fake->requests[0];
    $body = json_decode((string) $request->getBody(), true);
    expect($body['to'])->toBe(['explicit@example.test'])->and($body['from'])->toBe('sender@example.test')
        ->and($request->getHeaderLine('Idempotency-Key'))->toBe('notification:'.$input->notificationId)
        ->and($request->getMethod())->toBe('POST');
});
it('normalizes provider failure without exposing details or retrying', function () {
    $fake = new S9BFakeResend;
    $fake->fail = true;
    $input = s9bInput();
    $adapter = new ResendNotificationTransport(new Client($fake), s9bAuthority($input), 'sender@example.test');
    expect($adapter->send((new NotificationRenderer)->render($input)))->toBe(ProcessingFailure::ProcessingFailed)
        ->and($fake->requests)->toHaveCount(1);
});
it('denies transport despite credentials rendered content and an optional customer email', function () {
    config(['services.resend.key' => 'synthetic-not-a-real-key', 'mail.from.address' => 'sender@example.test']);
    expect(app(ExternalEmailAuthority::class))->toBeInstanceOf(DisabledCustomerEmail::class);
    expect(fn () => app(ResendNotificationTransport::class)->send((new NotificationRenderer)->render(s9bInput())))
        ->toThrow(ApplicationError::class, 'notification_policy_disabled');
});
it('rejects tampered recipient or rendered content before any provider request', function () {
    $fake = new S9BFakeResend;
    $input = s9bInput();
    $adapter = new ResendNotificationTransport(new Client($fake), s9bAuthority($input), 'sender@example.test');
    $altered = s9bInput(['notificationId' => $input->notificationId, 'recipient' => 'other@example.test']);
    expect(fn () => $adapter->send((new NotificationRenderer)->render($altered)))->toThrow(ApplicationError::class, 'notification_policy_disabled');
    expect(fn () => $adapter->send(new RenderedEmail($input, 'changed', 'changed', 'changed')))->toThrow(ApplicationError::class, 'notification_policy_disabled');
    expect($fake->requests)->toBe([]);
});
it('never enters transport inside a database transaction', function () {
    $fake = new S9BFakeResend;
    $input = s9bInput();
    $adapter = new ResendNotificationTransport(new Client($fake), s9bAuthority($input), 'sender@example.test');
    DB::beginTransaction();
    try {
        expect(fn () => $adapter->send((new NotificationRenderer)->render($input)))->toThrow(LogicException::class, 'database transaction');
    } finally {
        DB::rollBack();
    }
    expect($fake->requests)->toBe([]);
});
it('dispatches deterministic bounded candidates only after a durable claim and does not queue twice', function () {
    $a = s9bNotice();
    $b = s9bNotice();
    s9bNotice(['created_at' => '2026-10-01T00:00Z']);
    $expected = [$a, $b];
    sort($expected);
    expect($this->dispatcher->dispatch())->toBe(2);
    $jobs = Bus::dispatched(DeliverNotificationJob::class);
    expect($jobs->map(fn ($job) => $job->notificationId)->all())->toBe($expected);
    foreach ($jobs as $job) {
        expect(DB::table('audit_logs')->where('operation_key', $job->claimOperationKey)->where('action', 'notification.claimed')->count())->toBe(1);
        expect(DB::table('notifications')->where('id', $job->notificationId)->value('delivery_status'))->toBe('Processing');
        expect(serialize($job))->not->toContain('optional@example.test', 'claim_token');
    }
    expect($this->dispatcher->dispatch(1))->toBe(1)->and($this->dispatcher->dispatch())->toBe(0);
    Bus::assertDispatchedTimes(DeliverNotificationJob::class, 3);
});
it('skips completed future exhausted and external records without destination lookup', function () {
    s9bNotice(['delivery_status' => 'Delivered', 'delivered_at' => '2026-09-30']);
    s9bNotice(['created_at' => '2026-10-02']);
    s9bNotice(['delivery_status' => 'Failed', 'last_error' => 'processing_failed', 'attempt_count' => 2]);
    s9bNotice(['payload' => '{"channel":"email"}']);
    expect($this->dispatcher->dispatch())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
    Bus::assertNothingDispatched();
});
it('completes in-app jobs without authorizer renderer or transport authority and safely skips replay', function () {
    $id = s9bNotice();
    $job = s9bJob();
    $denyIfCalled = new class implements ExternalEmailAuthority
    {
        public function authorize(string $notificationId): AuthorizedEmail
        {
            throw new RuntimeException('Must not resolve destinations for in-app.');
        }
    };
    $job->handle(app(ProcessingLifecycle::class), $this->operations, $denyIfCalled, new NotificationRenderer);
    $history = DB::table('notifications')->where('id', $id)->first();
    expect($history->delivery_status)->toBe('Delivered')->and($history->read_at)->toBeNull()->and($history->attempt_count)->toBe(1)
        ->and(json_decode($history->payload)->channel)->toBe('in_app');
    s9bRun($job);
    expect(DB::table('audit_logs')->count())->toBe(2)->and($this->dispatcher->dispatch())->toBe(0);
});
it('refuses queued IDs and foreign claim keys as authority to create a processing attempt', function () {
    $id = s9bNotice();
    s9bRun(new DeliverNotificationJob($id, (string) Str::uuid()));
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(0);
    $job = s9bJob();
    $other = s9bNotice();
    s9bRun(new DeliverNotificationJob($other, $job->claimOperationKey));
    expect(DB::table('notifications')->where('id', $other)->value('attempt_count'))->toBe(0);
});
it('recovers stale claims with a new job and prevents old worker completion or failure', function () {
    $id = s9bNotice();
    $old = s9bJob();
    $token = DB::table('notifications')->where('id', $id)->value('claim_token');
    $this->clock->at = '2026-10-01T01:01:00Z';
    $new = s9bJob();
    expect($new->claimOperationKey)->not->toBe($old->claimOperationKey);
    s9bRun($old);
    expect(DB::table('notifications')->where('id', $id)->value('delivery_status'))->toBe('Processing');
    expect(fn () => $this->service->acknowledge($this->operations->context('stale-ack'), $id, $token))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    expect(fn () => $this->service->recordFailure($this->operations->context('stale-fail'), $id, $token, ProcessingFailure::ProcessingFailed))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    s9bRun($new);
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(2)->and(DB::table('audit_logs')->count())->toBe(3);
});
it('retains recoverable claim after enqueue failure without resetting attempt budget', function () {
    $id = s9bNotice();
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')->once()->andReturnUsing(function () {
        expect(DB::connection()->transactionLevel())->toBe(0);
        expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing');
        throw new RuntimeException('queue secret');
    });
    $dispatcher = new RecoveryDispatcher($this->service, $this->operations, $bus);
    expect(fn () => $dispatcher->dispatch())->toThrow(ApplicationError::class, 'notification_enqueue_failed');
    expect($this->dispatcher->dispatch())->toBe(0);
    $this->clock->at = '2026-10-01T01:01:00Z';
    expect($this->dispatcher->dispatch())->toBe(1);
    $this->clock->at = '2026-10-01T01:02:00Z';
    expect($this->dispatcher->dispatch())->toBe(0)->and(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(2);
});
it('retries failed work only through Phase A and does not duplicate failure evidence', function () {
    $id = s9bNotice();
    $job = s9bJob();
    $token = DB::table('notifications')->value('claim_token');
    $op = $this->operations->context('failure:'.$job->claimOperationKey);
    $this->service->recordFailure($op, $id, $token, ProcessingFailure::ProcessingFailed);
    $this->service->recordFailure($op, $id, $token, ProcessingFailure::ProcessingFailed);
    $next = s9bJob();
    s9bRun($job);
    s9bRun($next);
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered')->and(DB::table('notifications')->value('attempt_count'))->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'notification.failed')->count())->toBe(1);
});
it('leaves claim recoverable and no partial acknowledgement when audit persistence fails', function () {
    $id = s9bNotice();
    $job = s9bJob();
    DB::connection('pgsql')->unprepared("CREATE FUNCTION s9b_reject_ack() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.action = 'notification.acknowledged' THEN RAISE EXCEPTION 'test'; END IF; RETURN NEW; END \$\$; CREATE TRIGGER s9b_reject_ack BEFORE INSERT ON audit_logs FOR EACH ROW EXECUTE FUNCTION s9b_reject_ack();");
    try {
        expect(fn () => s9bRun($job))->toThrow(QueryException::class);
    } finally {
        DB::connection('pgsql')->unprepared('DROP TRIGGER s9b_reject_ack ON audit_logs; DROP FUNCTION s9b_reject_ack();');
    }
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing')->and(DB::table('audit_logs')->count())->toBe(1);
    s9bRun($job);
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered')->and(DB::table('audit_logs')->count())->toBe(2);
});
it('does not execute another job while the same notification execution mutex is held', function () {
    $id = s9bNotice();
    $job = s9bJob();
    $lock = Cache::store('database')->lock('notification-execution:'.$id, 60);
    expect($lock->get())->toBeTrue();
    try {
        s9bRun($job);
        expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing');
    } finally {
        $lock->release();
    }
    s9bRun($job);
    s9bRun($job);
    expect(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1);
});
it('refuses unsafe transaction or timeout configuration before executing work', function () {
    s9bNotice();
    $job = s9bJob();
    DB::beginTransaction();
    try {
        expect(fn () => s9bRun($job))->toThrow(LogicException::class, 'database transaction');
    } finally {
        DB::rollBack();
    }
    config(['notification-processing.lease_seconds' => 30]);
    expect(fn () => s9bRun($job))->toThrow(LogicException::class, 'timeout');
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing');
});
it('exposes the bounded recovery command without adding a scheduler or email activation', function () {
    s9bNotice();
    s9bNotice();
    $this->artisan('notifications:dispatch-pending', ['--limit' => '1'])->expectsOutput('Queued 1 in-app processing jobs.')->assertExitCode(0);
    Bus::assertDispatchedTimes(DeliverNotificationJob::class, 1);
    $this->artisan('notifications:dispatch-pending', ['--limit' => 'bad'])->assertExitCode(1);
});

// Synthetic collaborator contract only. Production NotificationService deliberately refuses external claims.
it('exercises the isolated future-authorized job boundary with fake transport', function (string $mode) {
    $token = (string) Str::uuid();
    $key = (string) Str::uuid();
    $id = s9bNotice(['payload' => '{"channel":"email"}', 'delivery_status' => 'Processing', 'attempt_count' => 1,
        'locked_at' => '2026-10-01T01:00Z', 'lease_expires_at' => '2026-10-01T01:01Z', 'claim_token' => $token]);
    DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'entity_type' => 'NotificationRecord', 'entity_id' => $id,
        'action' => 'notification.claimed', 'actor_kind' => 'System', 'performed_at' => '2026-10-01T01:00Z',
        'reason' => 'synthetic test collaborator', 'operation_key' => $key]);
    $input = s9bInput(['notificationId' => $id, 'text' => $mode === 'invalid' ? '' : 'Explicit test content']);
    $authority = s9bAuthority($input);
    $fake = new S9BFakeResend;
    $fake->fail = $mode === 'failure';
    app()->instance(ResendNotificationTransport::class, new ResendNotificationTransport(new Client($fake), $authority, 'sender@example.test'));
    // Even a synthetic authorizer cannot bypass the real Phase A external-channel refusal.
    (new DeliverNotificationJob($id, $key))->handle(app(ProcessingLifecycle::class), $this->operations, $authority, new NotificationRenderer);
    expect($fake->requests)->toBe([]);
    $service = Mockery::mock(ProcessingLifecycle::class);
    $service->shouldReceive('claim')->once()->andReturn((object) ['claim_token' => $token]);
    if ($mode === 'delayed') {
        $this->clock->at = '2026-10-01T01:00:31Z';
        $service->shouldNotReceive('acknowledge');
        $service->shouldNotReceive('recordFailure');
    } elseif ($mode === 'success') {
        $service->shouldReceive('acknowledge')->once()->withArgs(fn ($op, $target, $lease) => $op->operationKey === 'ack:'.$key && $target === $id && $lease === $token)->andReturn((object) []);
        $service->shouldNotReceive('recordFailure');
    } else {
        $service->shouldReceive('recordFailure')->once()->withArgs(fn ($op, $target, $lease, $failure) => $op->operationKey === 'failure:'.$key && $target === $id && $lease === $token
            && $failure === ($mode === 'invalid' ? ProcessingFailure::InvalidPayload : ProcessingFailure::ProcessingFailed))->andReturn((object) []);
        $service->shouldNotReceive('acknowledge');
    }
    $job = new DeliverNotificationJob($id, $key);
    $job->handle($service, $this->operations, $authority, new NotificationRenderer);
    expect($fake->requests)->toHaveCount(in_array($mode, ['invalid', 'delayed'], true) ? 0 : 1);
    // Duplicate invocation must revalidate with Phase A; it is never authority merely because the job exists.
    $stale = Mockery::mock(ProcessingLifecycle::class);
    $stale->shouldReceive('claim')->once()->andThrow(new ApplicationError('notification_claim_expired'));
    $stale->shouldNotReceive('acknowledge');
    $stale->shouldNotReceive('recordFailure');
    $job->handle($stale, $this->operations, $authority, new NotificationRenderer);
    expect($fake->requests)->toHaveCount(in_array($mode, ['invalid', 'delayed'], true) ? 0 : 1);
    expect(fn () => $this->service->claim($this->operations->context('real-policy-check'), $id))->toThrow(ApplicationError::class, 'notification_policy_disabled');
})->with(['success', 'failure', 'invalid', 'delayed']);

function s9bWorker(array $input, bool $waitForLock = true): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/S9DeliveryWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
    $process->setInput(json_encode($input));
    $process->setTimeout(20);
    $process->start();
    if (! $waitForLock) {
        return $process;
    }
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
    throw new RuntimeException('Delivery worker missed barrier: '.$process->getOutput().$process->getErrorOutput());
}
function s9bWorkerResult(Process $process): string
{
    $process->wait();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    return trim(explode("\n", trim($process->getOutput()))[1] ?? '');
}
it('serializes two dispatchers scanning the same pending or expired candidate into one committed queue job', function (bool $expired) {
    $id = s9bNotice();
    if ($expired) {
        s9bJob();
    }
    $at = $expired ? '2026-10-01T01:01Z' : '2026-10-01T01:00Z';
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:NotificationRecord:'.$id]);
    $workers = [];
    try {
        $workers[] = s9bWorker(['mode' => 'dispatch', 'at' => $at]);
        $workers[] = s9bWorker(['mode' => 'dispatch', 'at' => $at]);
        $owner->commit();
        $results = array_map(s9bWorkerResult(...), $workers);
        sort($results);
        expect($results)->toBe(['0', '1'])->and(DB::table('jobs')->count())->toBe(1)
            ->and(DB::table('notifications')->value('attempt_count'))->toBe($expired ? 2 : 1)
            ->and(DB::table('audit_logs')->where('action', 'notification.claimed')->count())->toBe($expired ? 2 : 1);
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
})->with([false, true]);
it('serializes concurrent duplicate jobs without duplicate completion effects', function () {
    $id = s9bNotice();
    $job = s9bJob();
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:NotificationRecord:'.$id]);
    $workers = [];
    $input = ['mode' => 'job', 'at' => '2026-10-01T01:00Z', 'notification' => $id, 'key' => $job->claimOperationKey];
    try {
        $workers[] = s9bWorker($input); // First job holds execution mutex and waits on Phase A's source lock.
        $workers[] = s9bWorker($input, false);
        expect(s9bWorkerResult($workers[1]))->toBe('done');
        expect(DB::table('notifications')->value('delivery_status'))->toBe('Processing');
        $owner->commit();
        expect(s9bWorkerResult($workers[0]))->toBe('done');
        expect(DB::table('notifications')->value('delivery_status'))->toBe('Delivered')
            ->and(DB::table('audit_logs')->where('action', 'notification.acknowledged')->count())->toBe(1)
            ->and(DB::table('notifications')->value('attempt_count'))->toBe(1);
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
});
