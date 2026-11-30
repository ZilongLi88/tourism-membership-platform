<?php

use App\Enums\AuditActorKind;
use App\Models\Customer;
use App\Services\NotificationService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\PostgresLocks;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses()->group('services', 's0');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('S0 requires the isolated database and migration owner for setup.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    $this->db = DB::connection('pgsql_runtime');
    $this->transactions = new Transactions($this->db);
    $this->clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-09-15T10:00:00.123456Z');
        }
    };
    $this->operation = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::System), 's0-test-v1', new JsonObject((object) []), $this->clock);
    $this->customer = new Customer;
    $this->customer->display_name = 'S0 evidence fixture';
    $this->customer->save();
    $this->source = new SourceReference(SourceType::Customer, $this->customer->id);
    $this->message = new NotificationMessage($this->source, 'test-occurrence', $this->customer->id, 's0_test', new JsonObject((object) ['channel' => 'in_app', 'amount' => '1.01']));
});

afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
    DB::purge('s0_competitor');
});

it('commits audit and outbox on the runtime connection without sending or dispatching', function () {
    Queue::fake();
    Mail::fake();
    $id = (string) Str::uuid();
    [$audit, $notification] = $this->transactions->run($this->operation, function ($scope) use ($id) {
        expect($scope->connection->selectOne('SHOW transaction_isolation')->transaction_isolation)->toBe('read committed');
        $scope->connection->table('customers')->where('id', $this->customer->id)->update(['display_name' => 'Atomic change']);

        return [(new AuditWriter)->recordInTransaction($scope, $id, $this->source, 'customer_identity_changed', 'Explicit fixture change',
            before: new JsonObject((object) ['display_name' => 'S0 evidence fixture', 'date_of_birth' => null, 'phone' => null, 'phone_verified_at' => null]),
            after: new JsonObject((object) ['display_name' => 'Atomic change', 'date_of_birth' => null, 'phone' => null, 'phone_verified_at' => null])),
            (new NotificationService)->recordInTransaction($scope, $this->message)];
    });
    expect($audit->getConnectionName())->toBe('pgsql_runtime')->and($notification->getConnectionName())->toBe('pgsql_runtime')
        ->and($notification->created_at->format('u'))->toBe('123456')->and($notification->attempt_count)->toBe(0)
        ->and($audit->performed_by)->toBeNull()->and($audit->after_values->_operation->rule_version)->toBe('s0-test-v1')
        ->and($this->customer->refresh()->display_name)->toBe('Atomic change');
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
});

it('rolls back domain audit and outbox on failure and closes the scope', function () {
    $scope = null;
    expect(function () use (&$scope) {
        $this->transactions->run($this->operation, function ($current) use (&$scope) {
            $scope = $current;
            $current->connection->table('customers')->where('id', $this->customer->id)->update(['display_name' => 'Must roll back']);
            (new AuditWriter)->recordInTransaction($current, (string) Str::uuid(), $this->source, 's0_test', 'Rollback evidence');
            (new NotificationService)->recordInTransaction($current, $this->message);
            throw new RuntimeException('injected failure');
        });
    })->toThrow(RuntimeException::class, 'injected failure');
    expect(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0)
        ->and($this->customer->refresh()->display_name)->toBe('S0 evidence fixture')->and($this->db->transactionLevel())->toBe(0);
    expect(fn () => $scope->assertActive())->toThrow(LogicException::class);
});

it('rejects nested ownership and use outside or after the owning transaction', function () {
    expect(fn () => new TransactionScope($this->db, $this->operation))->toThrow(LogicException::class);
    $saved = $this->transactions->run($this->operation, function ($scope) {
        expect(fn () => $this->transactions->run($this->operation, fn () => null))->toThrow(LogicException::class);

        return $scope;
    });
    $this->transactions->run($this->operation, function () use ($saved) {
        expect(fn () => (new NotificationService)->recordInTransaction($saved, $this->message))->toThrow(LogicException::class);
    });
});

it('replays equal immutable outbox facts without resetting processing and rejects conflicting payload', function () {
    $service = new NotificationService;
    $first = $this->transactions->run($this->operation, fn ($scope) => $service->recordInTransaction($scope, $this->message));
    DB::table('notifications')->where('id', $first->id)->update(['read_at' => '2026-09-15T11:00:00Z', 'delivery_status' => 'Delivered', 'delivered_at' => '2026-09-15T11:00:00Z']);
    $replay = $this->transactions->run($this->operation, fn ($scope) => $service->recordInTransaction($scope, $this->message));
    expect($replay->id)->toBe($first->id)->and($replay->read_at)->not->toBeNull()->and($replay->delivery_status->value)->toBe('Delivered')->and(DB::table('notifications')->count())->toBe(1);
    $conflict = new NotificationMessage($this->source, 'test-occurrence', $this->customer->id, 's0_test', new JsonObject((object) ['amount' => '2.00']));
    expect(fn () => $this->transactions->run($this->operation, fn ($scope) => $service->recordInTransaction($scope, $conflict)))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('notifications')->value('payload'))->toContain('1.01');
});

it('replays stable audit identity and validates immutable evidence', function () {
    $writer = new AuditWriter;
    $id = (string) Str::uuid();
    $write = fn ($scope) => $writer->recordInTransaction($scope, $id, $this->source, 's0_test', 'Explicit reason', after: new JsonObject((object) ['value' => '1.00']));
    $first = $this->transactions->run($this->operation, $write);
    $again = $this->transactions->run($this->operation, $write);
    expect($again->id)->toBe($first->id)->and(DB::table('audit_logs')->count())->toBe(1);
    expect(fn () => $this->transactions->run($this->operation, fn ($scope) => $writer->recordInTransaction($scope, $id, $this->source, 's0_test', 'Changed reason')))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('rejects nonexistent logical sources and recipients before outbox insertion', function () {
    $missing = new SourceReference(SourceType::Customer, (string) Str::uuid());
    $message = new NotificationMessage($missing, 'test', $this->customer->id, 's0_test', new JsonObject((object) []));
    expect(fn () => $this->transactions->run($this->operation, fn ($scope) => (new NotificationService)->recordInTransaction($scope, $message)))->toThrow(ApplicationError::class, 'source_not_found');
    $message = new NotificationMessage($this->source, 'test', (string) Str::uuid(), 's0_test', new JsonObject((object) []));
    expect(fn () => $this->transactions->run($this->operation, fn ($scope) => (new NotificationService)->recordInTransaction($scope, $message)))->toThrow(ApplicationError::class, 'recipient_not_found');
    expect(DB::table('notifications')->count())->toBe(0);
});

it('uses ordered setting and Customer locks that exclude competing runtime writers', function () {
    config(['database.connections.s0_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s0_competitor');
    $locks = new PostgresLocks;
    $this->transactions->run($this->operation, function ($scope) use ($other, $locks) {
        $locks->sunValue($scope);
        $locks->customers($scope, [$this->customer->id, $this->customer->id]);
        $other->beginTransaction();
        try {
            expect($other->selectOne("SELECT pg_try_advisory_xact_lock(hashtextextended('tourism.schema.setting.sun_nzd_value', 0)) AS acquired")->acquired)->toBeFalse();
            expect(fn () => $other->select('SELECT id FROM customers WHERE id=? FOR UPDATE NOWAIT', [$this->customer->id]))->toThrow(QueryException::class);
        } finally {
            $other->rollBack();
        }
        expect(fn () => $locks->sunValue($scope))->toThrow(LogicException::class);
        expect(fn () => $locks->customers($scope, [$this->customer->id]))->toThrow(LogicException::class);
    });
    $other->transaction(fn () => expect($other->selectOne("SELECT pg_try_advisory_xact_lock(hashtextextended('tourism.schema.setting.sun_nzd_value', 0)) AS acquired")->acquired)->toBeTrue());
});

it('rolls back outbox when deferred database integrity fails at commit', function () {
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Fixture operator', 'role_reference' => 'Admin']);
    $reachedEnd = false;
    expect(function () use ($operator, &$reachedEnd) {
        $this->transactions->run($this->operation, function ($scope) use ($operator, &$reachedEnd) {
            (new NotificationService)->recordInTransaction($scope, $this->message);
            // A structurally valid adjustment fixture lacks the required deferred audit.
            // This is guard verification, not an S0 financial workflow.
            $scope->connection->table('sun_transactions')->insert([
                'id' => (string) Str::uuid(), 'customer_id' => $this->customer->id, 'transaction_type' => 'manual_adjustment',
                'signed_suns' => 1, 'operation_key' => $this->operation->operationKey, 'source_key' => 's0-deferred-test',
                'business_date' => '2026-09-15', 'performed_by' => $operator, 'reason' => 'Deferred guard fixture',
            ]);
            $reachedEnd = true;
        });
    })->toThrow(PDOException::class, 'same-transaction immutable audit');
    expect($reachedEnd)->toBeTrue()->and(DB::table('notifications')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('retains same-transaction database audit stamps and server-established initiator evidence', function () {
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Fixture operator', 'role_reference' => 'Admin']);
    $operation = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $operator), 's0-test-v1', new JsonObject((object) []), $this->clock);
    $id = (string) Str::uuid();
    $audit = $this->transactions->run($operation, function ($scope) use ($operator, $id) {
        $scope->connection->table('sun_transactions')->insert([
            'id' => $id, 'customer_id' => $this->customer->id, 'transaction_type' => 'manual_adjustment',
            'signed_suns' => 1, 'operation_key' => $scope->operation->operationKey, 'source_key' => 's0-audit-fixture',
            'business_date' => '2026-09-15', 'performed_by' => $operator, 'reason' => 'Audit fixture',
        ]);

        return (new AuditWriter)->recordInTransaction($scope, (string) Str::uuid(), new SourceReference(SourceType::SunTransaction, $id), 'fixture', 'Audit fixture',
            after: new JsonObject((object) ['customer_id' => $this->customer->id, 'signed_suns' => 1, 'correction_of_transaction_id' => null]));
    });
    expect($audit->refresh()->after_values->_schema_xact_id)->not->toBeEmpty()
        ->and(DB::table('sun_transactions')->count())->toBe(1);
});

it('retries the whole transaction with unchanged operation and outbox identity', function () {
    $attempts = 0;
    $record = $this->transactions->run($this->operation, function ($scope) use (&$attempts) {
        $attempts++;
        $record = (new NotificationService)->recordInTransaction($scope, $this->message);
        expect($record->id)->toBe($this->message->id)->and($scope->operation)->toBe($this->operation);
        if ($attempts < 3) {
            $scope->connection->statement("DO $$ BEGIN RAISE EXCEPTION 'serialization fixture' USING ERRCODE='40001'; END $$");
        }

        return $record;
    });
    expect($attempts)->toBe(3)->and($record->id)->toBe($this->message->id)->and(DB::table('notifications')->count())->toBe(1);
});

it('keeps Customer initiated audit separate from Operator authority', function () {
    $context = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::System, initiatingCustomerId: $this->customer->id), 's0-v1', new JsonObject((object) []), $this->clock);
    $audit = $this->transactions->run($context, fn ($scope) => (new AuditWriter)->recordInTransaction($scope, (string) Str::uuid(), $this->source, 'fixture', 'Initiator evidence'));
    expect($audit->actor_kind)->toBe(AuditActorKind::System)->and($audit->performed_by)->toBeNull()
        ->and($audit->after_values->_operation->initiating_customer_id)->toBe($this->customer->id);
});
