<?php

use App\Enums\AuditActorKind;
use App\Services\ActivityService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('services', 's8-phase-c');

function s8cInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}
function s8cOp(?string $admin, ?string $key = null, string $at = '2026-10-01T01:00Z', ?string $customer = null, ?string $account = null): OperationContext
{
    $clock = new class($at) implements Clock
    {
        public function __construct(private string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at);
        }
    };

    return new OperationContext($key ?? (string) Str::uuid(), new ActorContext($admin ? AuditActorKind::Operator : AuditActorKind::System, $admin, $customer, $account),
        's8-vip-v1', new JsonObject((object) []), $clock);
}
function s8cCustomer(array $values = [], int $days = 12): string
{
    $id = s8cInsert('customers', array_replace(['display_name' => 'Member', 'registered_at' => '2026-01-01', 'registration_source' => 'verified', 'member_status' => 'Active'], $values));
    foreach (range(1, max(1, $days)) as $day) {
        if ($days === 0) {
            break;
        }
        s8cInsert('travel_day_facts', ['customer_id' => $id, 'travel_date' => sprintf('2026-09-%02d', $day), 'source_type' => 'historical_import',
            'source_reference' => 'Verified original manifest', 'source_key' => (string) Str::uuid(), 'source_note' => 'Historical factual evidence',
            'imported_at' => '2026-09-20', 'verified_by' => test()->admin, 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
    }

    return $id;
}
function s8cGrant(string $customer, string $authorized = '2026-09-29T01:00Z', string $start = '2026-09-30'): string
{
    return s8cInsert('manual_vip_grants', ['customer_id' => $customer, 'granted_by' => test()->admin, 'granted_at' => $authorized,
        'effective_from' => BusinessDate::parse($start)->midnightUtc(), 'expires_at' => BusinessDate::parse($start)->shiftMonths(12)->midnightUtc(),
        'reason' => 'Approved grant', 'source_key' => (string) Str::uuid()]);
}
function s8cWithdraw(string $grant, ?string $effective = null): void
{
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-10-01T00:00Z', 'revoked_by' => test()->admin, 'revocation_reason' => 'Authorized']);
    s8cInsert('audit_logs', ['entity_type' => 'ManualVipGrant', 'entity_id' => $grant, 'action' => 'manual-vip.withdrawal', 'actor_kind' => 'Operator',
        'performed_by' => test()->admin, 'performed_at' => '2026-10-01T00:00Z', 'operation_key' => (string) Str::uuid(), 'reason' => 'Independent authorization',
        'after_values' => json_encode(['revoked_at' => '2026-10-01T00:00Z', 'effective_business_date' => $effective, 'authorization_reference' => 'approved/date'])]);
}
function s8cUntouched(): array
{
    $rows = [];
    foreach (['vip_activities', 'customers', 'membership_history', 'travel_day_facts', 'manual_vip_grants', 'payments', 'refunds', 'sun_transactions', 'bookings', 'booking_participants', 'referral_bonus_days', 'referral_reward_events'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $rows;
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S8 Phase C requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->admin = s8cInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->activity = s8cInsert('vip_activities', ['title' => 'VIP activity', 'starts_at' => '2026-11-01', 'capacity' => 1, 'publication_status' => 'Published', 'created_by' => $this->admin]);
    $this->service = app(ActivityService::class);
    $this->customer = s8cCustomer();
});
afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

function s8cStartWorker(array $input): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/S8CancellationWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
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
function s8cWorkerResult(Process $worker): string
{
    $worker->wait();
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());

    return trim(explode("\n", trim($worker->getOutput()))[1]);
}

function s8cRegistration(string $state = 'Confirmed'): string
{
    if ($state === 'Confirmed') {
        return test()->service->confirmRegistration(s8cOp(test()->admin), test()->activity, test()->customer)->id;
    }

    return s8cInsert('vip_activity_registrations', ['activity_id' => test()->activity, 'customer_id' => test()->customer,
        'registration_status' => $state, 'registered_at' => '2026-09-28']);
}
function s8cHistory(string $id): object
{
    $row = DB::table('vip_activity_registrations')->where('id', $id)->first();
    unset($row->registration_status, $row->updated_at);

    return $row;
}

it('cancels only the requested existing registration preserving history and releasing only Confirmed capacity', function (string $state, string $publication) {
    $id = s8cRegistration($state);
    $history = s8cHistory($id);
    $auditCount = DB::table('audit_logs')->count();
    $outboxCount = DB::table('notifications')->count();
    $pendingCustomer = s8cCustomer();
    $pending = s8cInsert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $pendingCustomer,
        'registration_status' => 'Pending', 'registered_at' => '2026-09-28']);
    DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => $publication]);
    $unchanged = s8cUntouched();
    $op = s8cOp($this->admin);
    $result = $this->service->cancelRegistration($op, $id, 'Requested cancellation');
    expect($result->registration_status)->toBe('Cancelled')->and($result->id)->toBe($id)
        ->and(s8cHistory($id))->toEqual($history)->and(s8cUntouched())->toBe($unchanged)
        ->and(DB::table('vip_activity_registrations')->where('id', $pending)->value('registration_status'))->toBe('Pending')
        ->and(DB::table('vip_activity_registrations')->where('registration_status', 'Confirmed')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe($auditCount + 1)->and(DB::table('notifications')->count())->toBe($outboxCount + 1);
    $audit = DB::table('audit_logs')->where('action', 'activity.registration-cancelled')->first();
    expect(json_decode($audit->before_values)->registration_status)->toBe($state)
        ->and(json_decode($audit->before_values)->confirmed_at)->toBe($history->confirmed_at);
    expect($this->service->cancelRegistration($op, $id, 'Requested cancellation'))->toEqual($result);
    // A committed receipt can replay after start without executing a new cancellation.
    expect($this->service->cancelRegistration(s8cOp($this->admin, $op->operationKey, '2026-12-01'), $id, 'Requested cancellation'))->toEqual($result);
    expect(DB::table('audit_logs')->count())->toBe($auditCount + 1)->and(DB::table('notifications')->count())->toBe($outboxCount + 1);
})->with([['Pending', 'Published'], ['Confirmed', 'Published'], ['Pending', 'Archived'], ['Confirmed', 'Archived']]);

it('uses a strict exact Auckland instant cutoff including equality and DST', function (string $at, bool $allowed) {
    $id = s8cRegistration('Pending');
    DB::table('vip_activities')->where('id', $this->activity)->update(['starts_at' => '2026-10-01T14:00:00+13:00']);
    if ($allowed) {
        expect($this->service->cancelRegistration(s8cOp($this->admin, at: $at), $id, 'Requested')->registration_status)->toBe('Cancelled');
    } else {
        expect(fn () => $this->service->cancelRegistration(s8cOp($this->admin, at: $at), $id, 'Requested'))
            ->toThrow(ApplicationError::class, 'activity_cancellation_cutoff');
        expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Pending')
            ->and(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
    }
})->with([['2026-10-01T00:59:59.999999Z', true], ['2026-10-01T01:00:00Z', false], ['2026-10-01T14:00:00+13:00', false], ['2026-10-01T01:00:00.000001Z', false]]);

it('refuses Customer System non-admin and disabled staff cancellation', function (string $kind) {
    $id = s8cRegistration('Pending');
    $admin = $this->admin;
    $account = null;
    if ($kind === 'staff') {
        DB::table('operators')->where('id', $admin)->update(['role_reference' => 'Staff']);
    } elseif ($kind === 'disabled') {
        $account = s8cInsert('auth_accounts', ['operator_id' => $admin, 'email' => 'admin@example.test', 'password' => 'hash', 'disabled_at' => '2026-09-01', 'email_verified_at' => '2026-08-01']);
    } else {
        $admin = null;
    }
    $op = s8cOp($admin, customer: $kind === 'customer' ? $this->customer : null, account: $account);
    expect(fn () => $this->service->cancelRegistration($op, $id, 'Requested'))->toThrow(ApplicationError::class, 'forbidden');
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Pending')
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with(['customer', 'system', 'staff', 'disabled']);

it('rejects conflicting scoped reuse and an unrelated already Cancelled row', function () {
    $id = s8cRegistration();
    $op = s8cOp($this->admin);
    $this->service->cancelRegistration($op, $id, 'Requested');
    expect(fn () => $this->service->cancelRegistration($op, $id, 'Different reason'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->service->cancelRegistration(s8cOp($this->admin), $id, 'Requested'))->toThrow(ApplicationError::class, 'registration_state_requires_review');
    expect(fn () => $this->service->confirmRegistration(s8cOp($this->admin), $this->activity, $this->customer))->toThrow(ApplicationError::class, 'registration_state_requires_review');
    expect(DB::table('audit_logs')->where('action', 'activity.registration-cancelled')->count())->toBe(1);
});

it('refuses contradictory Pending confirmation evidence and future registration facts', function (bool $snapshot) {
    $id = s8cInsert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $this->customer,
        'registration_status' => 'Pending', 'registered_at' => $snapshot ? '2026-09-28' : '2026-10-02',
        'qualification_rule_version' => $snapshot ? 'contradictory' : null]);
    expect(fn () => $this->service->cancelRegistration(s8cOp($this->admin), $id, 'Requested'))->toThrow(ApplicationError::class, 'registration_evidence_requires_review');
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Pending');
})->with([true, false]);

it('preserves historical eligibility after VIP loss or Inactive status without checking new admission eligibility', function (bool $manual) {
    if ($manual) {
        $this->customer = s8cCustomer(days: 0);
        s8cGrant($this->customer);
    }
    $id = s8cRegistration();
    $history = s8cHistory($id);
    DB::table('customers')->where('id', $this->customer)->update(['member_status' => 'Inactive']);
    if ($manual) {
        s8cWithdraw(DB::table('manual_vip_grants')->where('customer_id', $this->customer)->value('id'));
    }
    // Expired automatic qualification and withdrawn Manual VIP do not rewrite capture.
    if (! $manual) {
        DB::table('vip_activities')->where('id', $this->activity)->update(['starts_at' => '2027-11-01']);
    }
    $this->service->cancelRegistration(s8cOp($this->admin, at: $manual ? '2026-10-02T01:00Z' : '2027-10-02T01:00Z'), $id, 'Requested');
    expect(s8cHistory($id))->toEqual($history);
})->with([false, true]);

it('makes the cancelled place available only to a subsequent explicit confirmation', function () {
    $id = s8cRegistration();
    $next = s8cCustomer();
    $this->service->cancelRegistration(s8cOp($this->admin), $id, 'Requested');
    expect(DB::table('vip_activity_registrations')->count())->toBe(1);
    expect($this->service->confirmRegistration(s8cOp($this->admin), $this->activity, $next)->registration_status)->toBe('Confirmed');
    expect(DB::table('vip_activity_registrations')->where('registration_status', 'Confirmed')->count())->toBe(1)
        ->and(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Cancelled');
});

it('rolls cancellation and required audit outbox back on persistence failure', function (string $table, string $state) {
    $id = s8cRegistration($state);
    $before = [DB::table('vip_activity_registrations')->get()->toJson(), DB::table('audit_logs')->get()->toJson(), DB::table('notifications')->get()->toJson(), s8cUntouched()];
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s8c_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced cancellation failure'; END $$");
    $owner->statement("CREATE TRIGGER s8c_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s8c_fail()");
    try {
        expect(fn () => $this->service->cancelRegistration(s8cOp($this->admin), $id, 'Requested'))->toThrow(QueryException::class, 'forced cancellation failure');
        expect([DB::table('vip_activity_registrations')->get()->toJson(), DB::table('audit_logs')->get()->toJson(), DB::table('notifications')->get()->toJson(), s8cUntouched()])->toBe($before);
    } finally {
        $owner->statement("DROP TRIGGER s8c_fail ON public.{$table}");
        $owner->statement('DROP FUNCTION public.s8c_fail()');
    }
})->with([['audit_logs', 'Pending'], ['notifications', 'Pending'], ['audit_logs', 'Confirmed'], ['notifications', 'Confirmed']]);

it('serializes duplicate cancellation confirmation archive and capacity amendment races', function (string $firstMode, string $secondMode, bool $sameKey) {
    $id = s8cRegistration($firstMode === 'confirm' || $secondMode === 'confirm' ? 'Pending' : 'Confirmed');
    $history = s8cHistory($id);
    $row = DB::table('vip_activities')->where('id', $this->activity)->first();
    $catalog = (object) array_intersect_key((array) $row, array_flip(['title', 'description', 'starts_at', 'ends_at', 'location', 'capacity', 'publication_status', 'created_by']));
    foreach (['starts_at', 'ends_at'] as $field) {
        $catalog->$field = $catalog->$field === null ? null : CarbonImmutable::parse($catalog->$field)->utc()->format('Y-m-d H:i:s.uP');
    }
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:VipActivity:'.$this->activity]);
    $key = (string) Str::uuid();
    $base = ['admin' => $this->admin, 'activity' => $this->activity, 'customer' => $this->customer, 'registration' => $id, 'expected' => $catalog];
    $workers = [];
    try {
        $workers[] = s8cStartWorker($base + ['mode' => $firstMode, 'operation' => $key]);
        $workers[] = s8cStartWorker($base + ['mode' => $secondMode, 'operation' => $sameKey ? $key : (string) Str::uuid()]);
        $owner->commit();
        [$a, $b] = array_map(s8cWorkerResult(...), $workers);
        expect(json_decode($a))->not->toBeNull();
        if ($firstMode === 'cancel' && $secondMode === 'confirm' || $firstMode === 'cancel' && $secondMode === 'cancel' && ! $sameKey) {
            expect($b)->toBe('registration_state_requires_review');
        } else {
            expect(json_decode($b))->not->toBeNull($b);
        }
        if ($sameKey) {
            expect(json_decode($a))->toEqual(json_decode($b));
        }
        expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Cancelled')
            ->and(DB::table('audit_logs')->where('action', 'activity.registration-cancelled')->count())->toBe(1)
            ->and(DB::table('notifications')->where('notification_type', 'activity.registration-cancelled')->count())->toBe(1);
        if ($firstMode !== 'confirm') {
            expect(s8cHistory($id))->toEqual($history);
        } else {
            expect(DB::table('vip_activity_registrations')->where('id', $id)->value('confirmed_at'))->not->toBeNull();
        }
        if ($firstMode === 'archive' || $secondMode === 'archive') {
            expect(DB::table('vip_activities')->where('id', $this->activity)->value('publication_status'))->toBe('Archived');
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
})->with([['cancel', 'cancel', true], ['cancel', 'cancel', false], ['confirm', 'cancel', false], ['cancel', 'confirm', false],
    ['archive', 'cancel', false], ['cancel', 'archive', false], ['amend', 'cancel', false], ['cancel', 'amend', false]]);
