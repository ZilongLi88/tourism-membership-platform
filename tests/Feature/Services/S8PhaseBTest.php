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

uses()->group('services', 's8-phase-b');

function s8bInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}
function s8bOp(?string $admin, ?string $key = null, string $at = '2026-10-01T01:00Z', ?string $customer = null, ?string $account = null): OperationContext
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
function s8bCustomer(array $values = [], int $days = 12): string
{
    $id = s8bInsert('customers', array_replace(['display_name' => 'Member', 'registered_at' => '2026-01-01', 'registration_source' => 'verified', 'member_status' => 'Active'], $values));
    foreach (range(1, max(1, $days)) as $day) {
        if ($days === 0) {
            break;
        }
        s8bInsert('travel_day_facts', ['customer_id' => $id, 'travel_date' => sprintf('2026-09-%02d', $day), 'source_type' => 'historical_import',
            'source_reference' => 'Verified original manifest', 'source_key' => (string) Str::uuid(), 'source_note' => 'Historical factual evidence',
            'imported_at' => '2026-09-20', 'verified_by' => test()->admin, 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
    }

    return $id;
}
function s8bGrant(string $customer, string $authorized = '2026-09-29T01:00Z', string $start = '2026-09-30'): string
{
    return s8bInsert('manual_vip_grants', ['customer_id' => $customer, 'granted_by' => test()->admin, 'granted_at' => $authorized,
        'effective_from' => BusinessDate::parse($start)->midnightUtc(), 'expires_at' => BusinessDate::parse($start)->shiftMonths(12)->midnightUtc(),
        'reason' => 'Approved grant', 'source_key' => (string) Str::uuid()]);
}
function s8bWithdraw(string $grant, ?string $effective = null): void
{
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-10-01T00:00Z', 'revoked_by' => test()->admin, 'revocation_reason' => 'Authorized']);
    s8bInsert('audit_logs', ['entity_type' => 'ManualVipGrant', 'entity_id' => $grant, 'action' => 'manual-vip.withdrawal', 'actor_kind' => 'Operator',
        'performed_by' => test()->admin, 'performed_at' => '2026-10-01T00:00Z', 'operation_key' => (string) Str::uuid(), 'reason' => 'Independent authorization',
        'after_values' => json_encode(['revoked_at' => '2026-10-01T00:00Z', 'effective_business_date' => $effective, 'authorization_reference' => 'approved/date'])]);
}
function s8bUntouched(): array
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
        throw new RuntimeException('S8 Phase B requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->admin = s8bInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->activity = s8bInsert('vip_activities', ['title' => 'VIP activity', 'starts_at' => '2026-11-01', 'capacity' => 1, 'publication_status' => 'Published', 'created_by' => $this->admin]);
    $this->service = app(ActivityService::class);
});
afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

it('confirms automatic VIP on the confirmation business date and only writes registration audit and outbox', function () {
    $customer = s8bCustomer();
    $before = s8bUntouched();
    $op = s8bOp($this->admin);
    $result = $this->service->confirmRegistration($op, $this->activity, $customer);
    expect($result->registration_status)->toBe('Confirmed')->and($result->eligibility_date)->toBe('2026-10-01')
        ->and($result->qualification_source_snapshot)->toBe('rolling')->and($result->qualifying_days_snapshot)->toBe(12)
        ->and($result->membership_level_snapshot)->toBe('VIP')->and($result->manual_grant_id_snapshot)->toBeNull()
        ->and(s8bUntouched())->toBe($before)->and(DB::table('audit_logs')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
    $audit = json_decode(DB::table('audit_logs')->value('after_values'));
    expect($audit->customer_state->member_status)->toBe('Active')->and($audit->membership_evidence->evaluated_on)->toBe('2026-10-01')
        ->and($audit->membership_evidence->evaluated_at)->toBe($result->confirmed_at);
    expect($this->service->confirmRegistration($op, $this->activity, $customer))->toEqual($result);
    expect($this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toEqual($result);
    expect(DB::table('vip_activity_registrations')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
});

it('rejects new admission for Normal Inactive or unregistered Customers even with Manual VIP', function (string $case) {
    $customer = s8bCustomer($case === 'inactive' ? ['member_status' => 'Inactive'] : ($case === 'guest' || $case === 'guest-manual' ? ['registered_at' => null, 'member_status' => null, 'registration_source' => null] : []), $case === 'normal' ? 11 : 12);
    if ($case === 'guest-manual') {
        s8bGrant($customer);
    }
    expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(ApplicationError::class,
        $case === 'normal' ? 'activity_vip_required' : 'registered_active_customer_required');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
})->with(['normal', 'inactive', 'guest', 'guest-manual']);

it('refuses closed or late activities without reopening or changing history', function (string $status, bool $past) {
    $customer = s8bCustomer();
    DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => $status, 'starts_at' => $past ? '2026-09-30' : '2026-11-01']);
    expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(ApplicationError::class,
        $past ? 'late_activity_admission_requires_review' : 'activity_not_accepting_registrations');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0)->and(DB::table('vip_activities')->value('publication_status'))->toBe($status);
})->with([['Draft', false], ['Archived', false], ['Cancelled', false], ['Published', true]]);

it('uses Manual VIP effective Auckland dates including exclusive expiry and explicit withdrawals', function (string $authorized, string $start, bool $withdraw, ?string $effective, string $at, bool $valid) {
    $customer = s8bCustomer(days: 0);
    $grant = s8bGrant($customer, $authorized, $start);
    if ($withdraw) {
        s8bWithdraw($grant, $effective);
    }
    $before = s8bUntouched();
    if ($valid) {
        $result = $this->service->confirmRegistration(s8bOp($this->admin, at: $at), $this->activity, $customer);
        expect($result->manual_grant_id_snapshot)->toBe($grant)->and($result->qualification_source_snapshot)->toBe('manual_grant')
            ->and($result->eligibility_date)->toBe(BusinessDate::fromInstant(CarbonImmutable::parse($at))->value);
    } else {
        expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin, at: $at), $this->activity, $customer))->toThrow(ApplicationError::class, 'activity_vip_required');
        expect(DB::table('vip_activity_registrations')->count())->toBe(0);
    }
    expect(s8bUntouched())->toBe($before);
})->with([
    ['2026-09-30T00:00Z', '2026-10-01', false, null, '2026-10-01T01:00Z', true],
    ['2026-10-01T00:00Z', '2026-10-01', false, null, '2026-10-01T01:00Z', false],
    ['2026-10-01T00:00Z', '2026-10-01', false, null, '2026-10-01T11:00Z', true],
    ['2026-09-29T00:00Z', '2026-09-30', true, null, '2026-10-01T01:00Z', true],
    ['2026-09-29T00:00Z', '2026-09-30', true, null, '2026-10-01T11:00Z', false],
    ['2026-09-29T00:00Z', '2026-09-30', true, '2026-10-01', '2026-10-01T01:00Z', false],
    ['2026-09-29T00:00Z', '2026-09-30', true, '2026-10-03', '2026-10-01T11:00Z', true],
    ['2025-09-30T00:00Z', '2025-10-01', false, null, '2026-10-01T01:00Z', false],
]);

it('refuses ambiguous Manual VIP evidence rather than guessing a grant', function () {
    $customer = s8bCustomer();
    s8bGrant($customer);
    s8bGrant($customer);
    expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(ApplicationError::class, 'membership_evidence_requires_review');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
});

it('upgrades the canonical Pending row preserving its identity and registration time', function () {
    $customer = s8bCustomer();
    $id = s8bInsert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $customer, 'registration_status' => 'Pending', 'registered_at' => '2026-09-28']);
    $before = DB::table('vip_activity_registrations')->where('id', $id)->first();
    $result = $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer);
    $after = DB::table('vip_activity_registrations')->where('id', $id)->first();
    expect($result->id)->toBe($id)->and($after->registered_at)->toBe($before->registered_at)->and($after->created_at)->toBe($before->created_at)
        ->and(DB::table('vip_activity_registrations')->count())->toBe(1);
});

it('refuses cancelled or contradictory Pending history without overwriting it', function (string $case) {
    $customer = s8bCustomer();
    $values = ['activity_id' => $this->activity, 'customer_id' => $customer, 'registration_status' => $case === 'cancelled' ? 'Cancelled' : 'Pending', 'registered_at' => $case === 'future' ? '2027-01-01' : '2026-09-28'];
    if ($case === 'contradictory') {
        $values['membership_level_snapshot'] = 'Normal';
    }
    s8bInsert('vip_activity_registrations', $values);
    $before = DB::table('vip_activity_registrations')->get()->toJson();
    expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(ApplicationError::class);
    expect(DB::table('vip_activity_registrations')->get()->toJson())->toBe($before)->and(DB::table('notifications')->count())->toBe(0);
})->with(['cancelled', 'contradictory', 'future']);

it('counts only Confirmed places and refuses zero capacity', function (bool $zero) {
    $pending = s8bCustomer();
    s8bInsert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $pending, 'registration_status' => 'Pending', 'registered_at' => '2026-09-28']);
    $customer = s8bCustomer();
    if ($zero) {
        DB::table('vip_activities')->where('id', $this->activity)->update(['capacity' => 0]);
        expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(ApplicationError::class, 'activity_full');
    } else {
        $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer);
        expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $pending))->toThrow(ApplicationError::class, 'activity_full');
        expect(DB::table('vip_activity_registrations')->where('registration_status', 'Confirmed')->count())->toBe(1);
    }
})->with([false, true]);

it('rejects conflicting scoped keys without creating another canonical place', function () {
    $customer = s8bCustomer();
    $op = s8bOp($this->admin);
    $result = $this->service->confirmRegistration($op, $this->activity, $customer);
    $other = s8bCustomer();
    expect(fn () => $this->service->confirmRegistration($op, $this->activity, $other))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $changed = new OperationContext($op->operationKey, $op->actor, 'conflicting-rule', $op->command, $op->clock);
    expect(fn () => $this->service->confirmRegistration($changed, $this->activity, $customer))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('vip_activity_registrations')->value('id'))->toBe($result->id)->and(DB::table('notifications')->count())->toBe(1);
});

it('preserves confirmed evidence on later loss of membership Active status or Manual VIP and after archive', function (bool $manual) {
    $customer = s8bCustomer(days: $manual ? 0 : 12);
    $grant = $manual ? s8bGrant($customer) : null;
    $op = s8bOp($this->admin);
    $result = $this->service->confirmRegistration($op, $this->activity, $customer);
    $before = DB::table('vip_activity_registrations')->get()->toJson();
    if ($grant !== null) {
        s8bWithdraw($grant, '2026-10-01');
    }
    DB::table('customers')->where('id', $customer)->update(['member_status' => 'Inactive']);
    $this->service->archiveActivity(s8bOp($this->admin), $this->activity, 'Close admission');
    $counts = [DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    expect($this->service->confirmRegistration(s8bOp($this->admin, $op->operationKey, '2028-01-01'), $this->activity, $customer))->toEqual($result);
    expect($this->service->confirmRegistration(s8bOp($this->admin, at: '2028-01-01'), $this->activity, $customer))->toEqual($result);
    expect(DB::table('vip_activity_registrations')->get()->toJson())->toBe($before)
        ->and([DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($counts);
    expect(fn () => DB::table('vip_activity_registrations')->where('id', $result->id)->update(['qualifying_days_snapshot' => 500]))->toThrow(QueryException::class);
})->with([false, true]);

it('allows authenticated own-Customer requests without email and refuses missing cross-Customer or disabled account authority', function () {
    $customer = s8bCustomer();
    $account = s8bInsert('auth_accounts', ['customer_id' => $customer, 'password' => password_hash('secret', PASSWORD_BCRYPT)]);
    $key = (string) Str::uuid();
    $op = s8bOp(null, $key, customer: $customer, account: $account);
    expect(fn () => $this->service->confirmRegistration(s8bOp(null), $this->activity, $customer))->toThrow(ApplicationError::class, 'forbidden');
    $other = s8bCustomer();
    expect(fn () => $this->service->confirmRegistration($op, $this->activity, $other))->toThrow(ApplicationError::class, 'forbidden');
    $result = $this->service->confirmRegistration($op, $this->activity, $customer);
    expect($this->service->confirmRegistration($op, $this->activity, $customer))->toEqual($result);
    DB::table('auth_accounts')->where('id', $account)->update(['disabled_at' => '2026-10-01']);
    expect(fn () => $this->service->confirmRegistration($op, $this->activity, $customer))->toThrow(ApplicationError::class, 'forbidden');
    expect(DB::table('vip_activity_registrations')->count())->toBe(1);
});

it('refuses on-behalf new admissions for a disabled Customer account and non-Admin Operators', function () {
    $customer = s8bCustomer();
    s8bInsert('auth_accounts', ['customer_id' => $customer, 'password' => password_hash('secret', PASSWORD_BCRYPT), 'disabled_at' => '2026-09-01']);
    expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(ApplicationError::class, 'forbidden');
    $guide = s8bInsert('operators', ['display_name' => 'Guide', 'role_reference' => 'Operator']);
    expect(fn () => $this->service->confirmRegistration(s8bOp($guide), $this->activity, $customer))->toThrow(ApplicationError::class, 'forbidden');
});

it('pins one post-lock Auckland date for membership snapshot and confirmation even if the source clock crosses midnight', function () {
    $customer = s8bCustomer(days: 0);
    s8bGrant($customer, '2026-10-01T00:00Z', '2026-10-01');
    $clock = new class implements Clock
    {
        public int $calls = 0;

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse(++$this->calls === 1 ? '2026-10-01T10:59:59Z' : '2026-10-01T11:00:00Z');
        }
    };
    $base = s8bOp($this->admin);
    $op = new OperationContext($base->operationKey, $base->actor, $base->ruleVersion, $base->command, $clock);
    expect(fn () => $this->service->confirmRegistration($op, $this->activity, $customer))->toThrow(ApplicationError::class, 'activity_vip_required');
    expect($clock->calls)->toBe(1)->and(DB::table('vip_activity_registrations')->count())->toBe(0);
    $result = $this->service->confirmRegistration($op, $this->activity, $customer);
    expect($clock->calls)->toBe(2)->and($result->eligibility_date)->toBe('2026-10-02');
});

it('rolls registration snapshots audit and outbox back after intermediate persistence failure', function (string $table, bool $pending) {
    $customer = s8bCustomer();
    if ($pending) {
        s8bInsert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $customer, 'registration_status' => 'Pending', 'registered_at' => '2026-09-28']);
    }
    $before = [s8bUntouched(), DB::table('vip_activity_registrations')->get()->toJson(), DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s8b_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced persistence failure'; END $$");
    $owner->statement("CREATE TRIGGER s8b_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s8b_fail()");
    try {
        expect(fn () => $this->service->confirmRegistration(s8bOp($this->admin), $this->activity, $customer))->toThrow(QueryException::class, 'forced persistence failure');
        expect([s8bUntouched(), DB::table('vip_activity_registrations')->get()->toJson(), DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($before);
    } finally {
        $owner->statement("DROP TRIGGER s8b_fail ON public.{$table}");
        $owner->statement('DROP FUNCTION public.s8b_fail()');
    }
})->with([['audit_logs', false], ['notifications', false], ['audit_logs', true], ['notifications', true]]);

function s8bStartWorker(array $input): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/S8ConfirmationWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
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
function s8bWorkerResult(Process $worker): string
{
    $worker->wait();
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());

    return trim(explode("\n", trim($worker->getOutput()))[1]);
}

it('serializes the final place same-Customer requests and both archive confirmation orders', function (string $race) {
    $one = s8bCustomer();
    $two = $race === 'last-place' ? s8bCustomer() : $one;
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:VipActivity:'.$this->activity]);
    $key = (string) Str::uuid();
    $first = ['admin' => $this->admin, 'activity' => $this->activity, 'customer' => $one, 'mode' => $race === 'archive-first' ? 'archive' : 'confirm', 'operation' => $key];
    $second = ['admin' => $this->admin, 'activity' => $this->activity, 'customer' => $two, 'mode' => $race === 'confirm-first' ? 'archive' : 'confirm', 'operation' => $race === 'same-key' ? $key : (string) Str::uuid()];
    $workers = [];
    try {
        $workers[] = s8bStartWorker($first);
        $workers[] = s8bStartWorker($second);
        $owner->commit();
        [$a, $b] = array_map(s8bWorkerResult(...), $workers);
        if ($race === 'last-place') {
            expect(json_decode($a)->registration_status)->toBe('Confirmed')->and($b)->toBe('activity_full');
        } elseif ($race === 'archive-first') {
            expect(json_decode($a)->publication_status)->toBe('Archived')->and($b)->toBe('activity_not_accepting_registrations');
        } elseif ($race === 'confirm-first') {
            expect(json_decode($a)->registration_status)->toBe('Confirmed')->and(json_decode($b)->publication_status)->toBe('Archived');
        } else {
            expect(json_decode($a))->toEqual(json_decode($b));
        }
        $confirmed = $race === 'archive-first' ? 0 : 1;
        expect(DB::table('vip_activity_registrations')->where('registration_status', 'Confirmed')->count())->toBe($confirmed)
            ->and(DB::table('audit_logs')->where('action', 'activity.registration-confirmed')->count())->toBe($confirmed)
            ->and(DB::table('notifications')->where('notification_type', 'activity.registration-confirmed')->count())->toBe($confirmed);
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
})->with(['last-place', 'same-key', 'same-customer-new-key', 'archive-first', 'confirm-first']);

it('revalidates Active status and authoritative Manual VIP after waiting for the Customer lock', function (bool $manual) {
    $customer = s8bCustomer(days: $manual ? 0 : 12);
    $grant = $manual ? s8bGrant($customer) : null;
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('customers')->where('id', $customer)->lockForUpdate()->first();
    $worker = null;
    try {
        $worker = s8bStartWorker(['admin' => $this->admin, 'activity' => $this->activity, 'customer' => $customer, 'mode' => 'confirm', 'operation' => (string) Str::uuid()]);
        if ($manual) {
            DB::setDefaultConnection('pgsql');
            s8bWithdraw($grant, '2026-10-01');
            DB::setDefaultConnection('pgsql_runtime');
        } else {
            $owner->table('customers')->where('id', $customer)->update(['member_status' => 'Inactive']);
        }
        $owner->commit();
        expect(s8bWorkerResult($worker))->toBe($manual ? 'activity_vip_required' : 'registered_active_customer_required');
        expect(DB::table('vip_activity_registrations')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }
        if ($worker?->isRunning()) {
            $worker->stop();
        }
    }
})->with([false, true]);
