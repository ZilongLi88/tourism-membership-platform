<?php

use App\Enums\AuditActorKind;
use App\Services\NotificationService;
use App\Support\Notifications\ProcessingFailure;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('services', 's9-phase-a');

function s9Op(?string $key = null, string $at = '2026-10-01T01:00:00Z', ?string $customer = null, ?string $account = null): OperationContext
{
    $clock = new class($at) implements Clock
    {
        public function __construct(private string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at);
        }
    };

    return new OperationContext($key ?? (string) Str::uuid(), new ActorContext(AuditActorKind::System, initiatingCustomerId: $customer, initiatingAccountId: $account),
        's9-in-app-v1', new JsonObject((object) []), $clock);
}
function s9Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}
function s9Notice(array $values = []): string
{
    $id = (string) Str::uuid();
    DB::table('notifications')->insert(array_replace(['id' => $id, 'source_type' => 'Customer', 'source_id' => test()->customer,
        'source_key' => 'Customer:'.test()->customer.':'.$id, 'recipient_customer_id' => test()->customer, 'notification_type' => 'activity.created',
        'payload' => '{"channel":"in_app"}', 'created_at' => '2026-09-30', 'delivery_status' => 'Pending', 'attempt_count' => 0], $values));

    return $id;
}
function s9History(string $id): array
{
    return (array) DB::table('notifications')->where('id', $id)->first(['id', 'source_type', 'source_id', 'source_key', 'recipient_customer_id', 'notification_type', 'payload', 'created_at']);
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S9 requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['notification-processing.max_attempts' => 2, 'notification-processing.lease_seconds' => 60, 'notification-processing.batch_size' => 2]);
    Mail::fake();
    Queue::fake();
    Http::preventStrayRequests();
    $this->customer = s9Insert('customers', ['display_name' => 'Recipient', 'registered_at' => '2026-01-01', 'registration_source' => 'verified', 'member_status' => 'Active', 'email' => 'shared@example.test']);
    $this->account = s9Insert('auth_accounts', ['customer_id' => $this->customer, 'password' => 'hash']);
    $this->service = app(NotificationService::class);
});
afterEach(function () {
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Queue::assertNothingPushed();
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('preserves producer participation replay conflict and rollback without transport', function () {
    $source = new SourceReference(SourceType::Customer, $this->customer);
    $message = new NotificationMessage($source, 'approved', $this->customer, 'activity.created', new JsonObject((object) ['channel' => 'in_app']));
    $transactions = new Transactions(DB::connection());
    $record = $transactions->run(s9Op(), fn ($scope) => $this->service->recordInTransaction($scope, $message));
    expect($transactions->run(s9Op(), fn ($scope) => $this->service->recordInTransaction($scope, $message))->id)->toBe($record->id);
    $changed = new NotificationMessage($source, 'approved', $this->customer, 'activity.created', new JsonObject((object) ['channel' => 'in_app', 'different' => true]));
    expect(fn () => $transactions->run(s9Op(), fn ($scope) => $this->service->recordInTransaction($scope, $changed)))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $transactions->run(s9Op(), function ($scope) use ($source) {
        $this->service->recordInTransaction($scope, new NotificationMessage($source, 'rollback', $this->customer, 'activity.created', new JsonObject((object) ['channel' => 'in_app'])));
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');
    expect(DB::table('notifications')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('selects bounded deterministically ordered read-only candidates including expired leases', function () {
    $a = s9Notice();
    $b = s9Notice();
    $c = s9Notice(['created_at' => '2026-09-30T01:00Z', 'delivery_status' => 'Failed', 'last_error' => 'processing_failed', 'attempt_count' => 1]);
    $d = s9Notice(['created_at' => '2026-09-30T02:00Z', 'delivery_status' => 'Processing', 'attempt_count' => 1,
        'locked_at' => '2026-10-01T00:59Z', 'lease_expires_at' => '2026-10-01T01:00Z', 'claim_token' => (string) Str::uuid()]);
    $before = DB::table('notifications')->orderBy('id')->get()->toJson();
    $expected = [$a, $b];
    sort($expected);
    expect(array_column($this->service->deliveryCandidates(s9Op()), 'id'))->toBe($expected);
    expect(array_column($this->service->deliveryCandidates(s9Op(), 1), 'id'))->toBe([$expected[0]]);
    config(['notification-processing.batch_size' => 4]);
    expect(array_column($this->service->deliveryCandidates(s9Op()), 'id'))->toBe([...$expected, $c, $d]);
    expect(DB::table('notifications')->orderBy('id')->get()->toJson())->toBe($before)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('excludes and refuses ineligible or policy-disabled rows independent of Customer email', function (array $values, string $error) {
    $id = s9Notice($values);
    expect($this->service->deliveryCandidates(s9Op()))->toBe([]);
    expect(fn () => $this->service->claim(s9Op(), $id))->toThrow(ApplicationError::class, $error);
    expect(DB::table('audit_logs')->count())->toBe(0);
})->with([
    [['delivery_status' => 'Delivered', 'delivered_at' => '2026-09-30'], 'notification_not_claimable'],
    [['delivery_status' => 'Processing', 'locked_at' => '2026-10-01T00:59:30Z', 'lease_expires_at' => '2026-10-01T01:00:30Z', 'claim_token' => '11111111-1111-4111-8111-111111111111'], 'notification_not_claimable'],
    [['created_at' => '2026-10-02'], 'notification_not_claimable'],
    [['delivery_status' => 'Failed', 'last_error' => 'processing_failed', 'attempt_count' => 2], 'notification_attempts_exhausted'],
    [['payload' => '{"channel":"email"}'], 'notification_policy_disabled'],
    [['payload' => '{}'], 'notification_policy_disabled'],
    [['notification_type' => 'unknown_type'], 'notification_policy_disabled'],
]);

it('claims replays and completes one in-app attempt with token evidence and no event mutation', function () {
    $id = s9Notice();
    $history = s9History($id);
    $op = s9Op();
    $claim = $this->service->claim($op, $id);
    expect($claim->delivery_status)->toBe('Processing')->and($claim->attempt_count)->toBe(1)->and(Str::isUuid($claim->claim_token))->toBeTrue();
    expect($this->service->claim($op, $id))->toEqual($claim);
    expect(fn () => $this->service->claim(s9Op(), $id))->toThrow(ApplicationError::class, 'notification_not_claimable');
    $other = s9Notice();
    expect(fn () => $this->service->claim($op, $other))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $ack = s9Op();
    $done = $this->service->acknowledge($ack, $id, $claim->claim_token);
    expect($done->delivery_status)->toBe('Delivered')->and($done->delivered_at)->not->toBeNull()->and($done->read_at)->toBeNull();
    expect($this->service->acknowledge($ack, $id, $claim->claim_token))->toEqual($done);
    expect(fn () => $this->service->acknowledge($ack, $id, (string) Str::uuid()))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('audit_logs')->count())->toBe(2)->and(s9History($id))->toBe($history);
    expect(DB::table('audit_logs')->get()->toJson())->not->toContain($claim->claim_token);
    expect(fn () => $this->service->claim($op, $id))->toThrow(ApplicationError::class, 'notification_claim_expired');
});

it('recovers at exact lease expiry and rejects old authority for both result operations', function () {
    $id = s9Notice();
    $firstOp = s9Op();
    $first = $this->service->claim($firstOp, $id);
    expect(fn () => $this->service->acknowledge(s9Op(at: '2026-10-01T01:01Z'), $id, $first->claim_token))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    expect(fn () => $this->service->claim(s9Op($firstOp->operationKey, '2026-10-01T01:01Z'), $id))->toThrow(ApplicationError::class, 'notification_claim_expired');
    $next = $this->service->claim(s9Op(at: '2026-10-01T01:01Z'), $id);
    expect($next->claim_token)->not->toBe($first->claim_token)->and($next->attempt_count)->toBe(2);
    expect(fn () => $this->service->acknowledge(s9Op(at: '2026-10-01T01:01Z'), $id, $first->claim_token))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    expect(fn () => $this->service->recordFailure(s9Op(at: '2026-10-01T01:01Z'), $id, $first->claim_token, ProcessingFailure::ProcessingFailed))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    $this->service->acknowledge(s9Op(at: '2026-10-01T01:01Z'), $id, $next->claim_token);
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(2);
});

it('records bounded failure history without duplicating attempt counts or resetting the budget', function () {
    $id = s9Notice();
    $claim = $this->service->claim(s9Op(), $id);
    $op = s9Op();
    $failed = $this->service->recordFailure($op, $id, $claim->claim_token, ProcessingFailure::InvalidPayload);
    expect($failed->delivery_status)->toBe('Failed')->and($failed->attempt_count)->toBe(1);
    expect($this->service->recordFailure($op, $id, $claim->claim_token, ProcessingFailure::InvalidPayload))->toEqual($failed);
    expect(fn () => $this->service->recordFailure($op, $id, $claim->claim_token, ProcessingFailure::ProcessingFailed))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $second = $this->service->claim(s9Op(), $id);
    expect(DB::table('notifications')->where('id', $id)->value('last_error'))->toBe('invalid_payload');
    $this->service->recordFailure(s9Op(), $id, $second->claim_token, ProcessingFailure::ProcessingFailed);
    expect($this->service->deliveryCandidates(s9Op()))->toBe([]);
    expect(fn () => $this->service->claim(s9Op(), $id))->toThrow(ApplicationError::class, 'notification_attempts_exhausted');
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'notification.failed')->count())->toBe(2)
        ->and(DB::table('audit_logs')->get()->toJson())->toContain('invalid_payload')->toContain('processing_failed');
});

it('rejects foreign or invalid result transitions', function (string $method, string $state) {
    $id = s9Notice();
    $token = (string) Str::uuid();
    if ($state === 'Processing') {
        $this->service->claim(s9Op(), $id);
    }
    expect(fn () => $method === 'ack' ? $this->service->acknowledge(s9Op(), $id, $token) : $this->service->recordFailure(s9Op(), $id, $token, ProcessingFailure::ProcessingFailed))
        ->toThrow(ApplicationError::class, 'notification_claim_invalid');
})->with([['ack', 'Pending'], ['fail', 'Pending'], ['ack', 'Processing'], ['fail', 'Processing']]);

it('marks only the recipients notification read independently from processing and retains first read time', function () {
    $id = s9Notice();
    $claim = $this->service->claim(s9Op(), $id);
    $history = s9History($id);
    $op = s9Op(customer: $this->customer, account: $this->account);
    $result = $this->service->markRead($op, $id);
    expect($this->service->markRead($op, $id))->toEqual($result);
    expect($this->service->markRead(s9Op(at: '2026-10-02', customer: $this->customer, account: $this->account), $id))->toEqual($result);
    expect(DB::table('notifications')->where('id', $id)->value('delivery_status'))->toBe('Processing')
        ->and(DB::table('notifications')->where('id', $id)->value('claim_token'))->toBe($claim->claim_token)
        ->and(DB::table('audit_logs')->where('action', 'notification.read')->count())->toBe(1)->and(s9History($id))->toBe($history);
    $this->service->acknowledge(s9Op(), $id, $claim->claim_token);
    expect(CarbonImmutable::parse(DB::table('notifications')->where('id', $id)->value('read_at'))->utc()->format('Y-m-d H:i:s.uP'))->toBe($result->read_at);
});

it('refuses cross recipient disabled missing and System read authority', function (string $case) {
    $id = s9Notice();
    $customer = $this->customer;
    $account = $this->account;
    if ($case === 'cross') {
        $customer = s9Insert('customers', ['display_name' => 'Other', 'registered_at' => '2026-01-01', 'registration_source' => 'verified', 'member_status' => 'Active']);
        $account = s9Insert('auth_accounts', ['customer_id' => $customer, 'password' => 'hash']);
    } elseif ($case === 'disabled') {
        DB::table('auth_accounts')->where('id', $account)->update(['disabled_at' => '2026-09-01']);
    } elseif ($case === 'missing') {
        $account = null;
    } else {
        $customer = null;
        $account = null;
    }
    expect(fn () => $this->service->markRead(s9Op(customer: $customer, account: $account), $id))->toThrow(ApplicationError::class, 'forbidden');
    expect(DB::table('notifications')->value('read_at'))->toBeNull()->and(DB::table('audit_logs')->count())->toBe(0);
})->with(['cross', 'disabled', 'missing', 'system']);

it('refuses recipient contexts for internal processing and validates configured bounds', function () {
    $id = s9Notice();
    $op = s9Op(customer: $this->customer, account: $this->account);
    expect(fn () => $this->service->deliveryCandidates($op))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->service->claim($op, $id))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->service->deliveryCandidates(s9Op(), 3))->toThrow(InvalidArgumentException::class);
    config(['notification-processing.max_attempts' => 0]);
    expect(fn () => $this->service->claim(s9Op(), $id))->toThrow(LogicException::class);
});

it('rolls state and receipt back together if required audit persistence fails', function (string $method) {
    $id = s9Notice();
    $token = $method === 'ack' || $method === 'fail' ? $this->service->claim(s9Op(), $id)->claim_token : null;
    $before = DB::table('notifications')->where('id', $id)->first();
    $count = DB::table('audit_logs')->count();
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s9_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced audit failure'; END $$");
    $owner->statement('CREATE TRIGGER s9_fail BEFORE INSERT ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION public.s9_fail()');
    try {
        expect(fn () => match ($method) {
            'claim' => $this->service->claim(s9Op(), $id),
            'ack' => $this->service->acknowledge(s9Op(), $id, $token),
            'fail' => $this->service->recordFailure(s9Op(), $id, $token, ProcessingFailure::ProcessingFailed),
            default => $this->service->markRead(s9Op(customer: $this->customer, account: $this->account), $id),
        })->toThrow(QueryException::class, 'forced audit failure');
        expect(DB::table('notifications')->where('id', $id)->first())->toEqual($before)->and(DB::table('audit_logs')->count())->toBe($count);
    } finally {
        $owner->statement('DROP TRIGGER s9_fail ON public.audit_logs');
        $owner->statement('DROP FUNCTION public.s9_fail()');
    }
})->with(['claim', 'ack', 'fail', 'read']);

function s9StartWorker(array $input): Process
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
    throw new RuntimeException('Worker did not reach lock barrier: '.$process->getOutput().$process->getErrorOutput());
}
function s9WorkerResult(Process $worker): string
{
    $worker->wait();
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());

    return trim(explode("\n", trim($worker->getOutput()))[1]);
}

it('serializes competing claim recovery completion failure and recipient read operations', function (string $first, string $second, bool $sameKey, bool $expired) {
    $id = s9Notice();
    $token = null;
    if ($first !== 'claim' || $expired) {
        $token = $this->service->claim(s9Op(), $id)->claim_token;
    }
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:NotificationRecord:'.$id]);
    $base = ['notification' => $id, 'customer' => $this->customer, 'account' => $this->account, 'token' => $token,
        'at' => $expired ? '2026-10-01T01:01:00Z' : '2026-10-01T01:00:00Z'];
    $key = (string) Str::uuid();
    $workers = [];
    try {
        $workers[] = s9StartWorker($base + ['mode' => $first, 'operation' => $key]);
        $workers[] = s9StartWorker($base + ['mode' => $second, 'operation' => $sameKey ? $key : (string) Str::uuid()]);
        $owner->commit();
        [$a, $b] = array_map(s9WorkerResult(...), $workers);
        expect(json_decode($a))->not->toBeNull($a);
        if ($sameKey) {
            expect(json_decode($b))->toEqual(json_decode($a));
        } elseif ($first === 'claim') {
            expect($b)->toBe($second === 'claim' ? 'notification_not_claimable' : 'notification_claim_invalid');
        } elseif ($first === 'read' || $second === 'read') {
            expect(json_decode($b))->not->toBeNull($b);
            $row = DB::table('notifications')->where('id', $id)->first();
            expect($row->read_at)->not->toBeNull()->and($row->delivery_status)->toBe('Delivered');
        } else {
            expect($b)->toBe('notification_claim_invalid');
        }
        $row = DB::table('notifications')->where('id', $id)->first();
        expect($row->attempt_count)->toBe($expired ? 2 : 1)->and(DB::table('notifications')->count())->toBe(1);
        $action = ['claim' => 'notification.claimed', 'ack' => 'notification.acknowledged', 'fail' => 'notification.failed', 'read' => 'notification.read'][$first];
        expect(DB::table('audit_logs')->where('action', $action)->count())->toBe($expired && $first === 'claim' ? 2 : 1);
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
})->with([
    ['claim', 'claim', false, false], ['claim', 'claim', true, false], ['claim', 'claim', false, true],
    ['claim', 'ack', false, true], ['ack', 'fail', false, false], ['fail', 'ack', false, false],
    ['fail', 'fail', true, false], ['fail', 'fail', false, false], ['read', 'ack', false, false], ['ack', 'read', false, false],
]);

it('revalidates a previously scanned candidate after concurrent completion', function () {
    $id = s9Notice();
    $candidates = $this->service->deliveryCandidates(s9Op());
    $claim = $this->service->claim(s9Op(), $id);
    $this->service->acknowledge(s9Op(), $id, $claim->claim_token);
    expect($candidates[0]->id)->toBe($id)->and($this->service->deliveryCandidates(s9Op()))->toBe([]);
    expect(fn () => $this->service->claim(s9Op(), $candidates[0]->id))->toThrow(ApplicationError::class, 'notification_not_claimable');
});

it('never permits public processing to nest inside a domain transaction', function () {
    $id = s9Notice();
    expect(fn () => (new Transactions(DB::connection()))->run(s9Op(), fn () => $this->service->claim(s9Op(), $id)))
        ->toThrow(LogicException::class, 'exactly one owner');
    expect(DB::table('notifications')->value('delivery_status'))->toBe('Pending');
});

it('refuses clock rollback before the current claim began', function () {
    $id = s9Notice();
    $op = s9Op();
    $claim = $this->service->claim($op, $id);
    $early = s9Op(at: '2026-10-01T00:59:59Z');
    expect(fn () => $this->service->acknowledge($early, $id, $claim->claim_token))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    expect(fn () => $this->service->recordFailure($early, $id, $claim->claim_token, ProcessingFailure::ProcessingFailed))->toThrow(ApplicationError::class, 'notification_claim_invalid');
    expect(fn () => $this->service->claim(s9Op($op->operationKey, '2026-10-01T00:59:59Z'), $id))->toThrow(ApplicationError::class, 'notification_claim_expired');
});
