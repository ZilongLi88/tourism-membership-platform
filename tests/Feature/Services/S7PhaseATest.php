<?php

use App\Enums\AuditActorKind;
use App\Services\TravelCompletionService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Travel\ParticipantConfirmation;
use App\Support\Travel\ParticipantSettlement;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('services', 's7-phase-a');

function s7pInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s7pOp(string $admin, ?string $key = null, string $at = '2026-10-05T00:00Z'): OperationContext
{
    $clock = new class($at) implements Clock
    {
        public function __construct(private string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at);
        }
    };

    return new OperationContext($key ?? (string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $admin),
        's7-phase-a-v1', new JsonObject((object) []), $clock);
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Phase A requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->admin = s7pInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->customer = s7pInsert('customers', ['display_name' => 'Guest traveler']);
    $tour = s7pInsert('tours', ['title' => 'Evidence trip']);
    $this->departure = s7pInsert('departures', ['tour_id' => $tour, 'starts_at' => '2026-10-01T00:00Z', 'ends_at' => '2026-10-03T04:00Z',
        'start_date' => '2026-10-01', 'end_date' => '2026-10-03', 'status' => 'Published', 'capacity' => 3]);
    $this->booking = s7pInsert('bookings', ['departure_id' => $this->departure, 'booker_customer_id' => $this->customer,
        'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    $this->participant = s7pInsert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => $this->customer,
        'participant_identity_snapshot' => 'Original guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '10.00', 'cash_amount' => '110.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    $this->service = app(TravelCompletionService::class);
    $this->start = fn () => $this->service->captureTripStart(s7pOp($this->admin), $this->departure,
        CarbonImmutable::parse('2026-10-01T01:00Z'), 'driver-report-001', 'Admin verified actual start');
    $this->command = fn () => new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-01', '2026-10-03'],
        'attendance:'.$this->participant, 'Verified actual attendance');
});

it('captures evidenced operational start without pricing membership or inferring payment permission', function () {
    $before = (array) DB::table('booking_participants')->first();
    $result = ($this->start)();
    expect($result->status)->toBe('InProgress')->and($result->started_at)->toBe('2026-10-01 01:00:00.000000+00:00')
        ->and((array) DB::table('booking_participants')->first())->toBe($before)
        ->and(DB::table('departures')->value('starts_at'))->toContain('2026-10-01 00:00:00')
        ->and(DB::table('bookings')->value('status'))->toBe('Confirmed')
        ->and(DB::table('payments')->count())->toBe(0)->and(DB::table('travel_day_facts')->count())->toBe(0)
        ->and(DB::table('membership_history')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'travel.start-captured')->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe(1);
});

it('replays start and rejects conflicting or second captures without duplicate side effects', function () {
    $op = s7pOp($this->admin);
    $time = CarbonImmutable::parse('2026-10-01T01:00Z');
    $first = $this->service->captureTripStart($op, $this->departure, $time, 'driver', 'verified');
    expect($this->service->captureTripStart($op, $this->departure, $time, 'driver', 'verified'))->toEqual($first);
    expect(fn () => $this->service->captureTripStart($op, $this->departure, $time->addHour(), 'driver', 'verified'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => ($this->start)())->toThrow(ApplicationError::class, 'invalid_trip_start_evidence');
    expect(DB::table('audit_logs')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
});

it('rejects unsupported departure start state', function (string $status) {
    DB::table('departures')->update(['status' => $status]);
    expect(fn () => ($this->start)())->toThrow(ApplicationError::class, 'invalid_trip_start_evidence');
    expect(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
})->with(['Draft', 'Cancelled', 'InProgress']);

it('refuses future start and unconfirmed bookings without confirming them implicitly', function () {
    expect(fn () => $this->service->captureTripStart(s7pOp($this->admin, at: '2026-09-30T00:00Z'), $this->departure,
        CarbonImmutable::parse('2026-10-01T00:00Z'), 'report', 'verified'))->toThrow(ApplicationError::class);
    DB::table('bookings')->update(['status' => 'Pending', 'confirmed_at' => null]);
    expect(fn () => ($this->start)())->toThrow(ApplicationError::class, 'unconfirmed_booking');
    expect(DB::table('departures')->value('status'))->toBe('Published')->and(DB::table('audit_logs')->count())->toBe(0);
});

it('records only explicit canonical travel dates and pending confirmation preserving Guest or Member identity', function (bool $member) {
    if ($member) {
        DB::table('customers')->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'original']);
    }
    ($this->start)();
    $customer = (array) DB::table('customers')->first();
    $booking = (array) DB::table('bookings')->first();
    $result = $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)());
    $p = DB::table('booking_participants')->first();
    expect($result->participant_id)->toBe($this->participant)->and($result->settlement_status)->toBe('Pending')
        ->and(count($result->travel_day_fact_ids))->toBe(2)->and($p->travel_status)->toBe('Travelled')
        ->and($p->actual_completed_on)->toBe('2026-10-03')->and($p->actual_completed_at)->toBeNull()
        ->and($p->completion_confirmed_at)->toContain('2026-10-05')->and($p->own_eligibility_outcome)->toBeNull()
        ->and($p->own_settled_at)->toBeNull()->and($p->cash_amount)->toBe('110.00')->and($p->membership_snapshot_at)->toBeNull()
        ->and(DB::table('travel_day_facts')->orderBy('travel_date')->pluck('travel_date')->all())->toBe(['2026-10-01', '2026-10-03'])
        ->and((array) DB::table('customers')->first())->toBe($customer)->and((array) DB::table('bookings')->first())->toBe($booking)
        ->and(DB::table('membership_history')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(2)->and(DB::table('notifications')->count())->toBe(2);
})->with([false, true]);

it('records evidenced completion instant separately and normalizes date order on replay', function () {
    ($this->start)();
    $op = s7pOp($this->admin);
    $command = new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-03', '2026-10-01'], 'source', 'verified', CarbonImmutable::parse('2026-10-03T02:00Z'));
    $first = $this->service->confirmParticipant($op, $command);
    $sorted = new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-01', '2026-10-03'], 'source', 'verified', CarbonImmutable::parse('2026-10-03T02:00Z'));
    expect($this->service->confirmParticipant($op, $sorted))->toEqual($first)
        ->and(DB::table('booking_participants')->value('actual_completed_at'))->toContain('2026-10-03 02:00:00');
    expect(fn () => $this->service->confirmParticipant($op, ($this->command)()))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), $command))->toThrow(ApplicationError::class, 'travel_evidence_requires_review');
    expect(DB::table('travel_day_facts')->count())->toBe(2)->and(DB::table('audit_logs')->count())->toBe(2)->and(DB::table('notifications')->count())->toBe(2);
});

it('records NoShow without completion or qualifying facts and replays once', function () {
    ($this->start)();
    $op = s7pOp($this->admin);
    $command = new ParticipantConfirmation($this->participant, 'NoShow', [], 'attendance', 'Verified absence');
    $first = $this->service->confirmParticipant($op, $command);
    expect($this->service->confirmParticipant($op, $command))->toEqual($first)
        ->and(DB::table('booking_participants')->value('travel_status'))->toBe('NoShow')
        ->and(DB::table('booking_participants')->value('completion_confirmed_at'))->toBeNull()
        ->and(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('refuses missing start evidence premature confirmation and cancelled attendance', function () {
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(ApplicationError::class, 'unconfirmed_travel_context');
    ($this->start)();
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin, at: '2026-10-02T00:00Z'), ($this->command)()))->toThrow(ApplicationError::class, 'unconfirmed_travel_context');
    DB::table('booking_participants')->update(['travel_status' => 'Cancelled']);
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(ApplicationError::class, 'travel_evidence_requires_review');
    expect(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(1);
});

it('refuses preexisting canonical evidence including Invalid facts instead of replacing it', function (string $validity) {
    ($this->start)();
    $fact = s7pInsert('travel_day_facts', ['customer_id' => $this->customer, 'participant_id' => $this->participant, 'travel_date' => '2026-10-01',
        'source_type' => 'system_trip', 'source_reference' => 'existing', 'source_key' => 'existing', 'verified_by' => $this->admin,
        'verified_at' => '2026-10-04', 'validity_status' => $validity]);
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(ApplicationError::class, 'travel_evidence_requires_review');
    expect(DB::table('travel_day_facts')->value('id'))->toBe($fact)->and(DB::table('booking_participants')->value('travel_status'))->toBe('Booked');
})->with(['Valid', 'Invalid']);

it('rejects contradictory date or attendance requests', function (string $attendance, array $dates, ?string $instant) {
    expect(fn () => new ParticipantConfirmation($this->participant, $attendance, $dates, 'source', 'reason', $instant === null ? null : CarbonImmutable::parse($instant)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    ['Travelled', [], null], ['Travelled', ['2026-10-01', '2026-10-01'], null], ['NoShow', ['2026-10-01'], null],
    ['Cancelled', [], null], ['Travelled', ['2026-10-01'], '2026-10-03T00:00Z'],
]);

it('refuses future or before-start factual chronology', function (string $date) {
    ($this->start)();
    $command = new ParticipantConfirmation($this->participant, 'Travelled', [$date], 'source', 'reason');
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), $command))->toThrow(ApplicationError::class, 'invalid_travel_chronology');
    expect(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('booking_participants')->value('travel_status'))->toBe('Booked');
})->with(['2026-09-30', '2026-10-06']);

it('requires existing Admin authority for both operations', function () {
    DB::table('operators')->where('id', $this->admin)->update(['role_reference' => 'Operator']);
    expect(fn () => ($this->start)())->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(ApplicationError::class, 'forbidden');
});

it('rolls back the entire operation if audit or outbox persistence fails', function (string $operation, string $table) {
    if ($operation === 'confirm') {
        ($this->start)();
    }
    $before = [];
    foreach (['departures', 'booking_participants', 'travel_day_facts', 'audit_logs', 'notifications'] as $name) {
        $before[$name] = DB::table($name)->get()->toJson();
    }
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s7p_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced persistence failure'; END $$");
    $owner->statement("CREATE TRIGGER s7p_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s7p_fail()");
    try {
        expect(fn () => $operation === 'start' ? ($this->start)() : $this->service->confirmParticipant(s7pOp($this->admin, at: '2026-10-05T00:00:00.684296Z'), ($this->command)()))->toThrow(QueryException::class);
        foreach ($before as $name => $rows) {
            expect(DB::table($name)->get()->toJson())->toBe($rows);
        }
    } finally {
        $owner->statement("DROP TRIGGER s7p_fail ON public.{$table}");
        $owner->statement('DROP FUNCTION public.s7p_fail()');
    }
})->with([['start', 'audit_logs'], ['start', 'notifications'], ['confirm', 'audit_logs'], ['confirm', 'notifications']]);

it('preserves Phase A and admits only the five approved S7 operations', function () {
    $methods = array_filter((new ReflectionClass(TravelCompletionService::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($m) => ! $m->isConstructor());
    $names = array_map(fn ($m) => $m->name, $methods);
    sort($names);
    expect($names)->toBe(['captureTripStart', 'confirmParticipant', 'correctTravelEvidence', 'finalizeDeparture', 'settleParticipant']);
    foreach (['membership_history', 'sun_transactions', 'referral_reward_events', 'referral_bonus_days'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('serializes same-participant confirmations and safely replays or rejects concurrent conflicting intent', function (bool $conflict) {
    ($this->start)();
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('booking_participants')->where('id', $this->participant)->lockForUpdate()->first();
    $workers = [];
    $key = (string) Str::uuid();
    try {
        foreach ([0, 1] as $i) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/S7ConfirmationWorker.php')], base_path(),
                ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $process->setInput(json_encode(['admin' => $this->admin, 'participant' => $this->participant, 'operation' => $key,
                'reason' => $conflict && $i === 1 ? 'conflicting testimony' : 'verified attendance']));
            $process->setTimeout(20);
            $process->start();
            $workers[] = $process;
        }
        $deadline = microtime(true) + 10;
        do {
            $waiting = 0;
            foreach ($workers as $process) {
                $pid = json_decode(explode("\n", $process->getOutput())[0])->pid ?? null;
                if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
                    $waiting++;
                }
            }
            if ($waiting === 2) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($waiting)->toBe(2);
        $owner->commit();
        $outputs = [];
        foreach ($workers as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $outputs[] = trim(explode("\n", trim($process->getOutput()))[1] ?? 'missing');
        }
        if ($conflict) {
            expect(count(array_filter($outputs, fn ($v) => $v === 'idempotency_conflict')))->toBe(1);
        } else {
            expect(json_decode($outputs[0]))->toEqual(json_decode($outputs[1]));
        }
        expect(DB::table('travel_day_facts')->count())->toBe(2)
            ->and(DB::table('audit_logs')->where('action', 'travel.participant-confirmed')->count())->toBe(1)
            ->and(DB::table('notifications')->where('notification_type', 'travel.participant-confirmed')->count())->toBe(1)
            ->and(DB::table('booking_participants')->value('settlement_status'))->toBe('Pending');
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        foreach ($workers as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
})->with([false, true]);

it('requires an existing start receipt and confirmed Booking rather than inferring them from status', function () {
    DB::table('departures')->update(['status' => 'InProgress']);
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(ApplicationError::class, 'unconfirmed_travel_context');
    DB::table('departures')->update(['status' => 'Published']);
    ($this->start)();
    DB::table('bookings')->update(['status' => 'Pending']);
    expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(ApplicationError::class, 'unconfirmed_travel_context');
    expect(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('booking_participants')->value('travel_status'))->toBe('Booked');
});

it('rejects competing outer transaction ownership for both operations', function () {
    DB::beginTransaction();
    try {
        expect(fn () => ($this->start)())->toThrow(LogicException::class, 'exactly one owner');
        expect(fn () => $this->service->confirmParticipant(s7pOp($this->admin), ($this->command)()))->toThrow(LogicException::class, 'exactly one owner');
    } finally {
        DB::rollBack();
    }
    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('preserves one precise confirmation instant with an advancing clock through replay and settlement', function () {
    ($this->start)();
    $clock = new class implements Clock
    {
        public int $reads = 0;

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-10-05T00:00:00.684296Z')->addMicroseconds($this->reads++);
        }
    };
    $operation = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $this->admin),
        'timestamp-evidence-v1', new JsonObject((object) []), $clock);
    $command = new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-01', '2026-10-03'],
        'precise-attendance', 'Verified partial attendance', CarbonImmutable::parse('2026-10-03T03:00:00.123456Z'));
    $result = $this->service->confirmParticipant($operation, $command);
    $participant = DB::table('booking_participants')->find($this->participant);
    $instant = fn ($value) => CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s.uP');
    expect($instant($participant->completion_confirmed_at))->toBe('2026-10-05 00:00:00.684296+00:00')
        ->and($instant($participant->actual_completed_at))->toBe('2026-10-03 03:00:00.123456+00:00')
        ->and($instant(DB::table('audit_logs')->where('action', 'travel.participant-confirmed')->value('performed_at')))->toBe($instant($participant->completion_confirmed_at));
    $facts = DB::table('travel_day_facts')->orderBy('travel_date')->get();
    expect($facts->pluck('travel_date')->all())->toBe(['2026-10-01', '2026-10-03']);
    foreach ($facts as $fact) {
        expect($instant($fact->verified_at))->toBe($instant($participant->completion_confirmed_at));
    }
    $reads = $clock->reads;
    expect($this->service->confirmParticipant($operation, $command))->toEqual($result)
        ->and($clock->reads)->toBe($reads)
        ->and(DB::table('travel_day_facts')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'travel.participant-confirmed')->count())->toBe(1)
        ->and(DB::table('booking_participants')->find($this->participant))->toEqual($participant);
    $settled = $this->service->settleParticipant(s7pOp($this->admin, at: '2026-10-05T00:00:01Z'), new ParticipantSettlement($this->participant, 'precise-attendance', 'Verified settlement'));
    expect($settled->status)->toBe('Succeeded');
});

it('uses precise NoShow operation evidence without creating travel facts', function () {
    ($this->start)();
    $this->service->confirmParticipant(s7pOp($this->admin, at: '2026-10-05T00:00:00.684296Z'),
        new ParticipantConfirmation($this->participant, 'NoShow', [], 'no-show-precision', 'Verified absence'));
    $participant = DB::table('booking_participants')->find($this->participant);
    expect(CarbonImmutable::parse($participant->status_recorded_at)->format('u'))->toBe('684296')
        ->and(CarbonImmutable::parse($participant->status_recorded_at)->equalTo(CarbonImmutable::parse(DB::table('audit_logs')->where('action', 'travel.participant-confirmed')->value('performed_at'))))->toBeTrue()
        ->and($participant->completion_confirmed_at)->toBeNull()
        ->and(DB::table('travel_day_facts')->count())->toBe(0);
});
