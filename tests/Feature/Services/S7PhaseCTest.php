<?php

use App\Enums\AuditActorKind;
use App\Enums\ValidityStatus;
use App\Services\ReferralService;
use App\Services\TravelCompletionService;
use App\Support\Financial\FinancialContext;
use App\Support\Referrals\FirstEvidence;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\Transactions;
use App\Support\Travel\ParticipantConfirmation;
use App\Support\Travel\ParticipantSettlement;
use App\Support\Travel\TravelEvidenceCorrection;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('services', 's7-phase-c');

function s7cInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s7cOp(string $admin, ?string $key = null, string $at = '2026-10-05T00:00Z'): OperationContext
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
    $this->admin = s7cInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->customer = s7cInsert('customers', ['display_name' => 'Guest traveler']);
    $tour = s7cInsert('tours', ['title' => 'Evidence trip']);
    $this->departure = s7cInsert('departures', ['tour_id' => $tour, 'starts_at' => '2026-10-01T00:00Z', 'ends_at' => '2026-10-03T04:00Z',
        'start_date' => '2026-10-01', 'end_date' => '2026-10-03', 'status' => 'Published', 'capacity' => 3]);
    $this->booking = s7cInsert('bookings', ['departure_id' => $this->departure, 'booker_customer_id' => $this->customer,
        'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    $this->participant = s7cInsert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => $this->customer,
        'participant_identity_snapshot' => 'Original guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '10.00', 'cash_amount' => '110.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    config(['referrals.enabled' => false, 'referrals.approval_reference' => 'explicitly-disabled']);
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->service = app(TravelCompletionService::class);
    $this->start = fn () => $this->service->captureTripStart(s7cOp($this->admin), $this->departure,
        CarbonImmutable::parse('2026-10-01T01:00Z'), 'driver-report-001', 'Admin verified actual start');
    $this->prepare = function (array $dates = ['2026-10-01'], int $prior = 0) {
        for ($i = 1; $i <= $prior; $i++) {
            s7cInsert('travel_day_facts', ['customer_id' => $this->customer, 'travel_date' => sprintf('2026-09-%02d', $i), 'source_type' => 'historical_import', 'source_reference' => 'verified-history', 'source_key' => (string) Str::uuid(), 'verified_by' => $this->admin, 'verified_at' => '2026-09-20', 'imported_at' => '2026-09-20', 'source_note' => 'verified past dates', 'validity_status' => 'Valid']);
        }
        ($this->start)();
        $this->service->confirmParticipant(s7cOp($this->admin), new ParticipantConfirmation($this->participant, 'Travelled', $dates, 'attendance:'.$this->participant, 'Verified actual attendance'));
    };
    $this->settlement = fn (?string $history = null, ?FirstEvidence $first = null) => new ParticipantSettlement($this->participant, 'attendance:'.$this->participant, 'Verified settlement', $history, $first);
    $this->command = fn () => new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-01', '2026-10-03'],
        'attendance:'.$this->participant, 'Verified actual attendance');
});

function s7cCorrection(string $id, string $date = '2026-10-02', ValidityStatus $status = ValidityStatus::Valid): TravelEvidenceCorrection
{
    DB::statement("SET TIME ZONE 'UTC'");
    $row = json_decode(DB::selectOne('SELECT to_jsonb(f) AS snapshot FROM travel_day_facts f WHERE id=?', [$id])->snapshot);

    return new TravelEvidenceCorrection($id, BusinessDate::parse($date), $row->participant_id, $status,
        'Verified corrected manifest', 'Original manifest error', new JsonObject($row));
}

function s7cProtected(): array
{
    $result = [];
    foreach (['booking_participants', 'travel_day_facts', 'membership_history', 'sun_transactions', 'referral_reward_events', 'referral_bonus_days', 'payments', 'refunds'] as $table) {
        $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $result;
}

it('finalizes individually settled travel without rewriting any participant fact history or money', function () {
    ($this->prepare)();
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    $before = s7cProtected();
    $result = $this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'Verified closure');
    expect($result->status)->toBe('Completed')->and(s7cProtected())->toBe($before)
        ->and(DB::table('bookings')->value('status'))->toBe('Completed')
        ->and(DB::table('departures')->value('completed_confirmed_by'))->toBe($this->admin)
        ->and(DB::table('audit_logs')->where('action', 'travel.departure-finalized')->count())->toBe(1)
        ->and(DB::table('notifications')->where('notification_type', 'travel.departure-finalized')->count())->toBe(1);
});

it('retains unresolved participants and permits retry only after individual resolution', function (bool $confirmed) {
    if ($confirmed) {
        ($this->prepare)();
    } else {
        ($this->start)();
    }
    $before = s7cProtected();
    $op = s7cOp($this->admin);
    $result = $this->service->finalizeDeparture($op, $this->departure, 'Verified closure');
    expect($result->status)->toBe('NeedsReview')->and($result->unresolved_participant_ids)->toBe([$this->participant])
        ->and(s7cProtected())->toBe($before)->and(DB::table('departures')->value('status'))->toBe('InProgress')
        ->and(DB::table('audit_logs')->where('action', 'travel.departure-finalized')->count())->toBe(0);
    if (! $confirmed) {
        $this->service->confirmParticipant(s7cOp($this->admin), new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-01'], 'attendance:'.$this->participant, 'Verified actual attendance'));
    }
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    expect($this->service->finalizeDeparture($op, $this->departure, 'Verified closure')->status)->toBe('Completed');
})->with([true, false]);

it('preserves mixed NoShow and cancelled records at closure', function (bool $cancelBooking) {
    DB::table('booking_participants')->update(['travel_status' => 'Cancelled']);
    if ($cancelBooking) {
        DB::table('bookings')->update(['status' => 'Cancelled', 'cancelled_at' => '2026-09-20']);
    }
    ($this->start)();
    $other = s7cInsert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => s7cInsert('customers', ['display_name' => 'Other']), 'tour_fee_amount' => '0.00', 'ticket_fee_amount' => '0.00', 'cash_amount' => '0.00', 'suns_used_total' => 0, 'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD', 'participant_identity_snapshot' => 'Other guest', 'travel_status' => 'Cancelled', 'status_recorded_at' => '2026-09-20']);
    $before = s7cProtected();
    expect($this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'Verified closure')->status)->toBe('Completed')
        ->and(s7cProtected())->toBe($before)->and(DB::table('bookings')->value('status'))->toBe($cancelBooking ? 'Cancelled' : 'Completed');
})->with([true, false]);

it('closes NoShow evidence without fabricated facts or rewards', function () {
    ($this->start)();
    $this->service->confirmParticipant(s7cOp($this->admin), new ParticipantConfirmation($this->participant, 'NoShow', [], 'no-show', 'Verified absence'));
    expect($this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'Verified closure')->status)->toBe('Completed')
        ->and(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('booking_participants')->value('travel_status'))->toBe('NoShow');
});

it('replays one authoritative finalization and rejects conflicting evidence', function () {
    DB::table('booking_participants')->update(['travel_status' => 'Cancelled']);
    ($this->start)();
    $op = s7cOp($this->admin);
    $first = $this->service->finalizeDeparture($op, $this->departure, 'Verified closure');
    $counts = [DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    expect($this->service->finalizeDeparture($op, $this->departure, 'Verified closure'))->toEqual($first)
        ->and($this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'Verified closure'))->toEqual($first);
    expect(fn () => $this->service->finalizeDeparture($op, $this->departure, 'different'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect([DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($counts);
});

it('refuses premature or unsupported closure states', function (string $status) {
    DB::table('departures')->update(['status' => $status]);
    expect(fn () => $this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'closure'))->toThrow(ApplicationError::class, 'invalid_departure_finalization');
})->with(['Draft', 'Published', 'Cancelled']);

it('corrects canonical evidence preserving source and original audit without fabricating factual processing dates', function () {
    ($this->prepare)();
    $id = DB::table('travel_day_facts')->value('id');
    $command = s7cCorrection($id);
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), $command);
    $fact = DB::table('travel_day_facts')->first();
    $audit = json_decode(DB::table('audit_logs')->where('action', 'history.fact-correction')->value('after_values'));
    $before = json_decode(DB::table('audit_logs')->where('action', 'history.fact-correction')->value('before_values'));
    expect($result->status)->toBe('NeedsReview')->and($result->review_impacts->participant_completion_review_ids)->toBe([$this->participant])
        ->and($fact->travel_date)->toBe('2026-10-02')
        ->and($fact->verified_at)->toContain('2026-10-05')->and($before->travel_date)->toBe('2026-10-01')
        ->and($audit->travel_date)->toBe('2026-10-02')->and($fact->source_key)->toBe($command->expected->object()->source_key)
        ->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('notifications')->where('notification_type', 'travel.evidence-corrected')->count())->toBe(1);
});

it('preserves posted daily rewards and their membership evidence and reports review impacts', function (string $date, ValidityStatus $validity) {
    ($this->prepare)();
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    $ledger = DB::table('sun_transactions')->get()->toJson();
    $history = DB::table('membership_history')->where('change_type', 'daily_evaluation')->get()->toJson();
    $participant = DB::table('booking_participants')->get()->toJson();
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id'), $date, $validity));
    expect($result->status)->toBe('NeedsReview')->and($result->review_impacts->ledger_ids)->toHaveCount(1)
        ->and($result->review_impacts->membership_history_ids)->toHaveCount(1)
        ->and(DB::table('sun_transactions')->get()->toJson())->toBe($ledger)
        ->and(DB::table('membership_history')->where('change_type', 'daily_evaluation')->get()->toJson())->toBe($history)
        ->and(DB::table('booking_participants')->get()->toJson())->toBe($participant);
})->with([['2026-10-02', ValidityStatus::Valid], ['2026-10-01', ValidityStatus::Invalid]]);

it('replays correction without repeating history audit or outbox and refuses stale or conflicting evidence', function () {
    ($this->prepare)();
    $id = DB::table('travel_day_facts')->value('id');
    $command = s7cCorrection($id);
    $op = s7cOp($this->admin);
    $result = $this->service->correctTravelEvidence($op, $command);
    $before = [s7cProtected(), DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    expect($this->service->correctTravelEvidence($op, $command))->toEqual($result);
    expect(fn () => $this->service->correctTravelEvidence($op, s7cCorrection($id, '2026-10-03')))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->service->correctTravelEvidence(s7cOp($this->admin), $command))->toThrow(ApplicationError::class, 'travel_evidence_changed_requires_review');
    expect([s7cProtected(), DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($before);
});

it('refuses future and duplicate canonical dates without replacing evidence', function (bool $future) {
    ($this->prepare)(['2026-10-01', '2026-10-03']);
    $id = DB::table('travel_day_facts')->where('travel_date', '2026-10-01')->value('id');
    $before = s7cProtected();
    expect(fn () => $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection($id, $future ? '2026-10-20' : '2026-10-03')))
        ->toThrow(ApplicationError::class, $future ? 'future_travel_fact' : 'travel_fact_conflict');
    expect(s7cProtected())->toBe($before);
})->with([true, false]);

it('rolls back closure or correction including all audit outbox and membership effects', function (string $operation, string $table) {
    ($this->prepare)();
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    $before = [s7cProtected(), DB::table('departures')->get()->toJson(), DB::table('bookings')->get()->toJson(), DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s7c_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced persistence failure'; END $$");
    $owner->statement("CREATE TRIGGER s7c_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s7c_fail()");
    try {
        expect(fn () => $operation === 'finalize'
            ? $this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'Verified closure')
            : $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id'))))->toThrow(QueryException::class);
        expect([s7cProtected(), DB::table('departures')->get()->toJson(), DB::table('bookings')->get()->toJson(), DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($before);
    } finally {
        $owner->statement("DROP TRIGGER s7c_fail ON public.{$table}");
        $owner->statement('DROP FUNCTION public.s7c_fail()');
    }
})->with([['finalize', 'audit_logs'], ['finalize', 'notifications'], ['correct', 'audit_logs'], ['correct', 'notifications']]);
it('corrects legacy factual evidence without repricing immutable legacy Own output', function () {
    ($this->prepare)();
    DB::setDefaultConnection('pgsql');
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--step' => 5, '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    DB::transaction(function () {
        DB::table('booking_participants')->where('id', $this->participant)->update([
            'membership_snapshot_at' => '2026-10-01T01:00Z', 'registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active',
            'membership_level_snapshot' => 'Normal', 'snapshot_qualification_source' => 'rolling', 'own_reward_rule_version' => 'legacy-v1',
            'own_reward_rate' => 2, 'own_qualifying_travel_days' => 1, 'own_calculated_suns' => 2, 'own_eligibility_outcome' => 'Eligible',
            'own_settled_at' => '2026-10-05T00:00Z', 'settlement_status' => 'Succeeded']);
        s7cInsert('sun_transactions', ['customer_id' => $this->customer, 'transaction_type' => 'own_travel_reward', 'signed_suns' => 2,
            'source_booking_id' => $this->booking, 'source_participant_id' => $this->participant, 'membership_level_snapshot' => 'Normal', 'reward_rate' => 2,
            'reward_rule_version' => 'legacy-v1', 'business_date' => '2026-10-01', 'posted_at' => '2026-10-05', 'source_key' => 'own:'.$this->participant,
            'operation_key' => 'legacy-operation']);
    });
    DB::setDefaultConnection('pgsql');
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    $before = DB::table('sun_transactions')->get()->toJson();
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id')));
    expect($result->status)->toBe('NeedsReview');
    expect(DB::table('sun_transactions')->get()->toJson())->toBe($before)->and(DB::table('membership_history')->where('change_type', 'daily_evaluation')->count())->toBe(0);
});

it('records referral correction impacts without changing bonus chronology or original beneficiary', function () {
    config(['referrals.enabled' => true, 'referrals.activation_date' => '2026-10-01', 'referrals.approval_reference' => 'explicit-test-approval']);
    $a = s7cInsert('customers', ['display_name' => 'A', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    app(ReferralService::class)->establish(s7cOp($this->admin), new RelationshipEvidence($this->customer, $a, 'original relationship', 'verified', CarbonImmutable::parse('2026-09-01')));
    $history = DB::table('referral_relationship_history')->value('id');
    $this->service = app(TravelCompletionService::class);
    ($this->prepare)(['2026-10-01', '2026-10-03']);
    $first = new FirstEvidence($this->customer, 'FirstConfirmed', 'independent prior-history review', 'Confirmed no earlier qualifying trip', BusinessDate::parse('2026-10-03'), $this->participant);
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)($history, $first));
    $before = [];
    foreach (['referral_reward_events', 'referral_bonus_days', 'sun_transactions', 'customers'] as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->where('travel_date', '2026-10-03')->value('id')));
    expect($result->status)->toBe('NeedsReview')->and($result->review_impacts->referral_event_ids)->toHaveCount(1)
        ->and($result->review_impacts->bonus_ids)->toHaveCount(1);
    foreach ($before as $table => $rows) {
        expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($rows);
    }
});
it('serializes concurrent closure or canonical correction with an existing participant mutation', function (string $mode) {
    ($this->prepare)();
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    $fact = DB::table('travel_day_facts')->value('id');
    $command = s7cCorrection($fact);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('booking_participants')->where('id', $this->participant)->lockForUpdate()->first();
    $workers = [];
    $key = (string) Str::uuid();
    try {
        foreach ([0, 1] as $i) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/S7ClosureWorker.php')], base_path(),
                ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $process->setInput(json_encode(['admin' => $this->admin, 'participant' => $this->participant, 'operation' => $key,
                'reason' => 'Original manifest error', 'mode' => $mode, 'departure' => $this->departure, 'fact' => $fact, 'date' => '2026-10-02', 'expected' => $command->expected->object()]));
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
        expect(json_decode($outputs[0]))->toEqual(json_decode($outputs[1]));
        $action = $mode === 'finalize' ? 'travel.departure-finalized' : 'travel.evidence-corrected';
        expect(DB::table('audit_logs')->where('action', $action)->count())->toBe(1)
            ->and(DB::table('notifications')->where('notification_type', $action)->count())->toBe(1)
            ->and(DB::table('sun_transactions')->count())->toBe(1);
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
})->with(['finalize', 'correct']);

it('does not close outstanding correction review merely because old rewards remain settled', function () {
    ($this->prepare)();
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id')));
    expect($this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'Review not resolved')->status)->toBe('NeedsReview')
        ->and(DB::table('departures')->value('status'))->toBe('InProgress');
});

it('preserves saved daily membership even without a linked reward', function () {
    DB::table('customers')->update(['registered_at' => null, 'member_status' => null]);
    ($this->prepare)();
    $this->service->settleParticipant(s7cOp($this->admin), ($this->settlement)());
    $before = DB::table('membership_history')->where('change_type', 'daily_evaluation')->get()->toJson();
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id'), '2026-10-01', ValidityStatus::Invalid));
    expect($result->status)->toBe('NeedsReview')->and($result->review_impacts->membership_history_ids)->toHaveCount(1)
        ->and(DB::table('membership_history')->where('change_type', 'daily_evaluation')->get()->toJson())->toBe($before)
        ->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('refuses unauthorized mutation and ambiguous nested transaction ownership', function () {
    ($this->prepare)();
    $staff = s7cInsert('operators', ['display_name' => 'Staff', 'role_reference' => 'Staff']);
    $command = s7cCorrection(DB::table('travel_day_facts')->value('id'));
    expect(fn () => $this->service->finalizeDeparture(s7cOp($staff), $this->departure, 'closure'))->toThrow(ApplicationError::class);
    expect(fn () => $this->service->correctTravelEvidence(s7cOp($staff), $command))->toThrow(ApplicationError::class);
    DB::beginTransaction();
    try {
        expect(fn () => $this->service->finalizeDeparture(s7cOp($this->admin), $this->departure, 'closure'))->toThrow(LogicException::class);
        expect(fn () => $this->service->correctTravelEvidence(s7cOp($this->admin), $command))->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }
});

it('flags existing first-completion evidence without inventing a referral award or rewriting Customer history', function () {
    ($this->prepare)();
    $first = new FirstEvidence($this->customer, 'FirstConfirmed', 'verified prior-history review', 'Confirmed first trip', BusinessDate::parse('2026-10-01'), $this->participant);
    (new Transactions(DB::connection()))->run(s7cOp($this->admin), function ($scope) use ($first) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$this->booking], [$this->customer]);
        app(ReferralService::class)->recordFirstEvidenceInTransaction($scope, $first, new OperationIds, $locks);
    });
    $before = DB::table('customers')->get()->toJson();
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id')));
    expect($result->status)->toBe('NeedsReview')->and($result->review_impacts->first_evidence_customer_ids)->toBe([$this->customer])
        ->and(DB::table('customers')->get()->toJson())->toBe($before)
        ->and(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('accepts a bounded evidence-note correction with no chronology or reward impact', function () {
    ($this->prepare)();
    $result = $this->service->correctTravelEvidence(s7cOp($this->admin), s7cCorrection(DB::table('travel_day_facts')->value('id'), '2026-10-01'));
    expect($result->status)->toBe('Corrected')->and($result->review_impacts->requires_review)->toBeFalse()
        ->and(DB::table('booking_participants')->value('actual_completed_on'))->toBe('2026-10-01')
        ->and(DB::table('sun_transactions')->count())->toBe(0);
});
