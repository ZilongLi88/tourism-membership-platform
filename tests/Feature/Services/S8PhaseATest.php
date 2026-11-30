<?php

use App\Enums\AuditActorKind;
use App\Services\ActivityService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('services', 's8-phase-a');

function s8aInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}
function s8aOp(string $admin, ?string $key = null): OperationContext
{
    $clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-10-01T00:00Z');
        }
    };

    return new OperationContext($key ?? (string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $admin), 's8-catalog-v1', new JsonObject((object) []), $clock);
}
function s8aFields(array $changes = []): array
{
    return array_replace(['title' => 'VIP gathering', 'starts_at' => CarbonImmutable::parse('2026-11-01T03:00Z'), 'capacity' => 2], $changes);
}
function s8aProtected(): array
{
    $result = [];
    foreach (['vip_activity_registrations', 'bookings', 'booking_participants', 'travel_day_facts', 'membership_history', 'sun_transactions', 'payments', 'refunds', 'referral_reward_events', 'referral_bonus_days'] as $table) {
        $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $result;
}
function s8aRegistrant(string $activity, string $status = 'Confirmed'): string
{
    $customer = s8aInsert('customers', ['display_name' => 'Historical registrant']);
    s8aInsert('vip_activity_registrations', ['activity_id' => $activity, 'customer_id' => $customer, 'registration_status' => $status,
        'registered_at' => '2026-09-20', 'confirmed_at' => '2026-09-21', 'membership_level_snapshot' => 'VIP',
        'qualification_source_snapshot' => 'rolling', 'qualifying_days_snapshot' => 12, 'qualification_rule_version' => 'captured-v1', 'confirmation_operation_key' => (string) Str::uuid()]);

    return $customer;
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S8 Phase A requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->admin = s8aInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->service = app(ActivityService::class);
    $this->id = (string) Str::uuid();
    $this->create = fn (array $fields = []) => $this->service->createActivity(s8aOp($this->admin), $this->id, s8aFields($fields));
});
afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('creates only a Draft catalog with explicit zero capacity allowed and no invented notification audience', function () {
    $before = s8aProtected();
    $op = s8aOp($this->admin);
    $result = $this->service->createActivity($op, $this->id, s8aFields(['capacity' => 0]));
    expect($result->publication_status)->toBe('Draft')->and($result->catalog->created_by)->toBe($this->admin)
        ->and($result->catalog->ends_at)->toBeNull()->and($result->catalog->capacity)->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(0)
        ->and(s8aProtected())->toBe($before);
    expect($this->service->createActivity($op, $this->id, s8aFields(['capacity' => 0])))->toEqual($result);
    expect(fn () => $this->service->createActivity($op, $this->id, s8aFields()))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->service->createActivity($op, (string) Str::uuid(), s8aFields(['capacity' => 0])))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('vip_activities')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe(1);
});

it('refuses invalid missing or unsupported catalog fields without writes', function (array $changes, ?string $missing) {
    $fields = s8aFields($changes);
    if ($missing !== null) {
        unset($fields[$missing]);
    }
    expect(fn () => $this->service->createActivity(s8aOp($this->admin), $this->id, $fields))->toThrow(InvalidArgumentException::class);
    expect(DB::table('vip_activities')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    [['title' => ' '], null], [['capacity' => null], null], [['capacity' => -1], null], [['capacity' => 1.5], null], [['capacity' => 2147483648], null],
    [['publication_status' => 'Published'], null], [['created_by' => 'forged'], null], [['starts_at' => 'tomorrow'], null],
    [['ends_at' => CarbonImmutable::parse('2026-10-01')], null], [[], 'title'], [[], 'starts_at'], [[], 'capacity'],
]);

it('publishes a valid Draft including zero capacity without reserving places', function () {
    ($this->create)(['capacity' => 0]);
    $before = s8aProtected();
    $op = s8aOp($this->admin);
    $result = $this->service->publishActivity($op, $this->id);
    expect($result->publication_status)->toBe('Published')->and(s8aProtected())->toBe($before);
    expect($this->service->publishActivity($op, $this->id))->toEqual($result);
    expect(DB::table('audit_logs')->where('action', 'activity.published')->count())->toBe(1);
    $other = (string) Str::uuid();
    $this->service->createActivity(s8aOp($this->admin), $other, s8aFields());
    expect(fn () => $this->service->publishActivity($op, $other))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('vip_activities')->where('id', $other)->value('publication_status'))->toBe('Draft');
});

it('refuses unsupported publication states and late publication', function (string $status, bool $past) {
    ($this->create)(['starts_at' => CarbonImmutable::parse($past ? '2026-09-01' : '2026-11-01')]);
    DB::table('vip_activities')->where('id', $this->id)->update(['publication_status' => $status]);
    expect(fn () => $this->service->publishActivity(s8aOp($this->admin), $this->id))->toThrow(ApplicationError::class, $past ? 'activity_publication_requires_review' : 'invalid_activity_state');
    expect(DB::table('audit_logs')->count())->toBe(1);
})->with([['Published', false], ['Archived', false], ['Cancelled', false], ['Draft', true]]);

it('refuses missing publication data even if an owner corrupted the required catalog invariant', function () {
    ($this->create)();
    // Invalid required data normally cannot exist. Owner-only fixture verifies service revalidation too.
    $owner = DB::connection('pgsql');
    $owner->statement('ALTER TABLE vip_activities ALTER COLUMN capacity DROP NOT NULL');
    $owner->table('vip_activities')->where('id', $this->id)->update(['capacity' => null]);
    expect(fn () => $this->service->publishActivity(s8aOp($this->admin), $this->id))->toThrow(InvalidArgumentException::class);
    expect(DB::table('vip_activities')->value('publication_status'))->toBe('Draft');
});

it('amends catalog with expected evidence and retains confirmed snapshots and exact replay receipts', function () {
    ($this->create)();
    $published = $this->service->publishActivity(s8aOp($this->admin), $this->id);
    $customer = s8aRegistrant($this->id);
    $before = s8aProtected();
    $expected = new JsonObject($published->catalog);
    $op = s8aOp($this->admin);
    $result = $this->service->amendActivity($op, $this->id, ['title' => 'Clearer title', 'description' => 'Details', 'capacity' => 1], $expected, 'Catalog clarification');
    expect($result->catalog->title)->toBe('Clearer title')->and($result->catalog->capacity)->toBe(1)
        ->and(s8aProtected())->toBe($before)->and(DB::table('notifications')->value('recipient_customer_id'))->toBe($customer);
    expect($this->service->amendActivity($op, $this->id, ['capacity' => 1, 'description' => 'Details', 'title' => 'Clearer title'], $expected, 'Catalog clarification'))->toEqual($result);
    expect(fn () => $this->service->amendActivity($op, $this->id, ['title' => 'Other'], $expected, 'Catalog clarification'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->service->amendActivity(s8aOp($this->admin), $this->id, ['title' => 'Stale'], $expected, 'Stale input'))->toThrow(ApplicationError::class, 'activity_catalog_conflict');
    expect(DB::table('notifications')->count())->toBe(1);
    $audit = json_decode(DB::table('audit_logs')->where('action', 'activity.amended')->value('before_values'));
    expect($audit->title)->toBe('VIP gathering');
});

it('allows prospective Draft details and refuses rescheduling obligations or capacity below confirmed places', function () {
    $created = ($this->create)();
    $result = $this->service->amendActivity(s8aOp($this->admin), $this->id, ['location' => 'Hall', 'ends_at' => CarbonImmutable::parse('2026-11-01T04:00Z')], new JsonObject($created->catalog), 'Complete details');
    s8aRegistrant($this->id);
    foreach ([['starts_at' => CarbonImmutable::parse('2026-11-01T03:30Z')], ['location' => 'Different venue'], ['ends_at' => null], ['capacity' => 0]] as $changes) {
        expect(fn () => $this->service->amendActivity(s8aOp($this->admin), $this->id, $changes, new JsonObject($result->catalog), 'Unapproved edit'))->toThrow(ApplicationError::class);
    }
    foreach (['publication_status', 'created_by', 'id', 'registered_at'] as $field) {
        expect(fn () => $this->service->amendActivity(s8aOp($this->admin), $this->id, [$field => 'forged'], new JsonObject($result->catalog), 'Forbidden'))->toThrow(InvalidArgumentException::class);
    }
    expect(DB::table('notifications')->count())->toBe(0);
});

it('archives Draft or Published without changing confirmations capacity or financial history', function (bool $publish) {
    $created = ($this->create)();
    if ($publish) {
        $created = $this->service->publishActivity(s8aOp($this->admin), $this->id);
    }
    s8aRegistrant($this->id);
    $before = s8aProtected();
    $op = s8aOp($this->admin);
    $result = $this->service->archiveActivity($op, $this->id, 'Close admission');
    expect($result->publication_status)->toBe('Archived')->and($result->catalog->capacity)->toBe(2)
        ->and(s8aProtected())->toBe($before)->and(DB::table('notifications')->value('notification_type'))->toBe('activity.archived');
    expect($this->service->archiveActivity($op, $this->id, 'Close admission'))->toEqual($result);
    expect(fn () => $this->service->archiveActivity($op, $this->id, 'Changed reason'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->service->archiveActivity(s8aOp($this->admin), $this->id, 'Repeat new operation'))->toThrow(ApplicationError::class, 'invalid_activity_state');
    expect(fn () => $this->service->amendActivity(s8aOp($this->admin), $this->id, ['title' => 'Reopen'], new JsonObject($created->catalog), 'Unsupported'))->toThrow(ApplicationError::class, 'invalid_activity_state');
    expect(DB::table('notifications')->count())->toBe(1)->and(DB::table('vip_activity_registrations')->value('registration_status'))->toBe('Confirmed');
})->with([false, true]);

it('refuses cancelled catalog editing and archive rather than redefining cancellation', function () {
    $created = ($this->create)();
    DB::table('vip_activities')->where('id', $this->id)->update(['publication_status' => 'Cancelled']);
    expect(fn () => $this->service->archiveActivity(s8aOp($this->admin), $this->id, 'Unsupported'))->toThrow(ApplicationError::class, 'invalid_activity_state');
    expect(fn () => $this->service->amendActivity(s8aOp($this->admin), $this->id, ['title' => 'Other'], new JsonObject($created->catalog), 'Unsupported'))->toThrow(ApplicationError::class, 'invalid_activity_state');
});

it('requires approved Admin authority and never nests outer transactions', function () {
    $created = ($this->create)();
    $operator = s8aInsert('operators', ['display_name' => 'Guide', 'role_reference' => 'Operator']);
    expect(fn () => $this->service->publishActivity(s8aOp($operator), $this->id))->toThrow(ApplicationError::class, 'forbidden');
    DB::beginTransaction();
    try {
        expect(fn () => $this->service->archiveActivity(s8aOp($this->admin), $this->id, 'Nested'))->toThrow(LogicException::class, 'exactly one owner');
    } finally {
        DB::rollBack();
    }
    expect(DB::table('vip_activities')->value('publication_status'))->toBe($created->publication_status);
});

it('rolls each catalog mutation back atomically on required persistence failures', function (string $mode, string $table) {
    $created = null;
    if ($mode !== 'create') {
        $created = ($this->create)();
        s8aRegistrant($this->id);
    }
    $before = [DB::table('vip_activities')->get()->toJson(), s8aProtected(), DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s8a_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced persistence failure'; END $$");
    $owner->statement("CREATE TRIGGER s8a_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s8a_fail()");
    try {
        expect(fn () => match ($mode) {
            'create' => ($this->create)(),
            'publish' => $this->service->publishActivity(s8aOp($this->admin), $this->id),
            'amend' => $this->service->amendActivity(s8aOp($this->admin), $this->id, ['title' => 'Changed'], new JsonObject($created->catalog), 'Edit'),
            'archive' => $this->service->archiveActivity(s8aOp($this->admin), $this->id, 'Archive'),
        })->toThrow(QueryException::class, 'forced persistence failure');
        expect([DB::table('vip_activities')->get()->toJson(), s8aProtected(), DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($before);
    } finally {
        $owner->statement("DROP TRIGGER s8a_fail ON public.{$table}");
        $owner->statement('DROP FUNCTION public.s8a_fail()');
    }
})->with([['create', 'vip_activities'], ['create', 'audit_logs'], ['publish', 'audit_logs'], ['publish', 'notifications'], ['amend', 'audit_logs'], ['amend', 'notifications'], ['archive', 'audit_logs'], ['archive', 'notifications']]);

it('serializes duplicate creation and competing lifecycle operations with post-lock revalidation', function (string $second) {
    $create = $second === 'create';
    $created = $create ? null : ($this->create)();
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    // The first writer owns the shared activity source lock; both service calls must wait.
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:VipActivity:'.$this->id]);
    $workers = [];
    $operation = (string) Str::uuid();
    try {
        foreach ([$create ? 'create' : 'archive', $second] as $mode) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/S8ActivityWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $worker->setInput(json_encode(['admin' => $this->admin, 'id' => $this->id, 'operation' => $operation, 'mode' => $mode, 'expected' => $created?->catalog]));
            $worker->setTimeout(20);
            $worker->start();
            $workers[] = $worker;
            $deadline = microtime(true) + 10;
            do {
                $pid = json_decode(explode("\n", $worker->getOutput())[0])->pid ?? null;
                $waiting = $pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists();
                if ($waiting) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            expect($waiting)->toBeTrue();
        }
        $owner->commit();
        $outputs = [];
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $outputs[] = trim(explode("\n", trim($worker->getOutput()))[1]);
        }
        if ($create) {
            expect(json_decode($outputs[0]))->toEqual(json_decode($outputs[1]))->and(DB::table('vip_activities')->count())->toBe(1)
                ->and(DB::table('audit_logs')->count())->toBe(1);
        } else {
            expect(json_decode($outputs[0])->publication_status)->toBe('Archived')->and($outputs[1])->toBe('invalid_activity_state')
                ->and(DB::table('audit_logs')->count())->toBe(2);
        }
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
})->with(['create', 'publish', 'amend']);

it('retains Phase A plus approved Phase B and C APIs within the approved post-A7 business inventory', function () {
    $methods = array_map(fn ($m) => $m->name, array_filter((new ReflectionClass(ActivityService::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($m) => ! $m->isConstructor()));
    sort($methods);
    expect($methods)->toBe(['amendActivity', 'archiveActivity', 'cancelRegistration', 'confirmRegistration', 'createActivity', 'publishActivity']);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $tables);
    expect($tables[1])->toHaveCount(23)->and(DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $tables[1])->count())->toBe(343);
});

it('restarts recipient discovery rather than acquiring a new Customer after the activity lock', function () {
    ($this->create)();
    $customer = s8aInsert('customers', ['display_name' => 'Concurrent registrant']);
    config(['database.connections.s8a_discovery' => config('database.connections.pgsql_runtime')]);
    $writer = DB::connection('s8a_discovery');
    $activity = $this->id;
    $inserted = false;
    DB::listen(function ($query) use (&$inserted, $writer, $activity, $customer) {
        if (! $inserted && $query->connectionName === 'pgsql_runtime'
            && str_starts_with($query->sql, 'select * from "vip_activity_registrations"') && ! str_contains($query->sql, 'for update')) {
            $inserted = true;
            $writer->table('vip_activity_registrations')->insert(['id' => (string) Str::uuid(), 'activity_id' => $activity, 'customer_id' => $customer,
                'registration_status' => 'Confirmed', 'registered_at' => '2026-09-20', 'confirmed_at' => '2026-09-21', 'membership_level_snapshot' => 'VIP',
                'qualification_source_snapshot' => 'rolling', 'qualifying_days_snapshot' => 12, 'qualification_rule_version' => 'old-capture', 'confirmation_operation_key' => (string) Str::uuid()]);
        }
    });
    try {
        $result = $this->service->archiveActivity(s8aOp($this->admin), $activity, 'Close admissions');
        expect($inserted)->toBeTrue()->and($result->publication_status)->toBe('Archived')
            ->and(DB::table('notifications')->count())->toBe(1)->and(DB::table('notifications')->value('recipient_customer_id'))->toBe($customer)
            ->and(DB::table('audit_logs')->where('action', 'activity.archived')->count())->toBe(1);
    } finally {
        DB::purge('s8a_discovery');
    }
});

it('scopes operation keys to the initiating Admin while still rejecting conflicting targets for that Admin', function () {
    $key = (string) Str::uuid();
    $first = $this->service->createActivity(s8aOp($this->admin, $key), $this->id, s8aFields());
    $otherAdmin = s8aInsert('operators', ['display_name' => 'Second Admin', 'role_reference' => 'Admin']);
    $otherId = (string) Str::uuid();
    $second = $this->service->createActivity(s8aOp($otherAdmin, $key), $otherId, s8aFields());
    expect($first->id)->not->toBe($second->id)->and(DB::table('audit_logs')->count())->toBe(2);
    expect($this->service->createActivity(s8aOp($this->admin, $key), $this->id, s8aFields()))->toEqual($first);
    expect($this->service->createActivity(s8aOp($otherAdmin, $key), $otherId, s8aFields()))->toEqual($second);
    expect(fn () => $this->service->createActivity(s8aOp($otherAdmin, $key), (string) Str::uuid(), s8aFields()))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('vip_activities')->count())->toBe(2);
    s8aRegistrant($this->id);
    $amended = $this->service->amendActivity(s8aOp($this->admin, $key), $this->id, ['title' => 'First edit'], new JsonObject($first->catalog), 'Clarify');
    $this->service->amendActivity(s8aOp($otherAdmin, $key), $this->id, ['title' => 'Second edit'], new JsonObject($amended->catalog), 'Clarify again');
    expect(DB::table('notifications')->where('notification_type', 'activity.amended')->count())->toBe(2);
});
