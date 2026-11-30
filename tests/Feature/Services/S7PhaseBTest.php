<?php

use App\Enums\AuditActorKind;
use App\Services\ReferralService;
use App\Services\TravelCompletionService;
use App\Support\Referrals\FirstEvidence;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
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

uses()->group('services', 's7-phase-b');

function s7bInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s7bOp(string $admin, ?string $key = null, string $at = '2026-10-05T00:00Z'): OperationContext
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
    $this->admin = s7bInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->customer = s7bInsert('customers', ['display_name' => 'Guest traveler']);
    $tour = s7bInsert('tours', ['title' => 'Evidence trip']);
    $this->departure = s7bInsert('departures', ['tour_id' => $tour, 'starts_at' => '2026-10-01T00:00Z', 'ends_at' => '2026-10-03T04:00Z',
        'start_date' => '2026-10-01', 'end_date' => '2026-10-03', 'status' => 'Published', 'capacity' => 3]);
    $this->booking = s7bInsert('bookings', ['departure_id' => $this->departure, 'booker_customer_id' => $this->customer,
        'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    $this->participant = s7bInsert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => $this->customer,
        'participant_identity_snapshot' => 'Original guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '10.00', 'cash_amount' => '110.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    config(['referrals.enabled' => false, 'referrals.approval_reference' => 'explicitly-disabled']);
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->service = app(TravelCompletionService::class);
    $this->start = fn () => $this->service->captureTripStart(s7bOp($this->admin), $this->departure,
        CarbonImmutable::parse('2026-10-01T01:00Z'), 'driver-report-001', 'Admin verified actual start');
    $this->prepare = function (array $dates = ['2026-10-01'], int $prior = 0) {
        for ($i = 1; $i <= $prior; $i++) {
            s7bInsert('travel_day_facts', ['customer_id' => $this->customer, 'travel_date' => sprintf('2026-09-%02d', $i), 'source_type' => 'historical_import', 'source_reference' => 'verified-history', 'source_key' => (string) Str::uuid(), 'verified_by' => $this->admin, 'verified_at' => '2026-09-20', 'imported_at' => '2026-09-20', 'source_note' => 'verified past dates', 'validity_status' => 'Valid']);
        }
        ($this->start)();
        $this->service->confirmParticipant(s7bOp($this->admin), new ParticipantConfirmation($this->participant, 'Travelled', $dates, 'attendance:'.$this->participant, 'Verified actual attendance'));
    };
    $this->settlement = fn (?string $history = null, ?FirstEvidence $first = null) => new ParticipantSettlement($this->participant, 'attendance:'.$this->participant, 'Verified settlement', $history, $first);
    $this->command = fn () => new ParticipantConfirmation($this->participant, 'Travelled', ['2026-10-01', '2026-10-03'],
        'attendance:'.$this->participant, 'Verified actual attendance');
});

it('settles each factual date with the resulting dated membership and preserves original facts and prices', function (int $prior, array $dates, array $suns) {
    ($this->prepare)($dates, $prior);
    $facts = DB::table('travel_day_facts')->orderBy('id')->get()->toJson();
    $booking = DB::table('bookings')->get()->toJson();
    $result = $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)());
    $history = DB::table('membership_history')->where('change_type', 'daily_evaluation')->orderBy('evaluated_on')->get();
    $ledger = DB::table('sun_transactions')->orderBy('business_date')->get();
    sort($dates);
    expect($result->status)->toBe('Succeeded')->and($result->own_suns)->toBe(array_sum($suns))
        ->and($ledger->pluck('signed_suns')->all())->toBe($suns)->and($ledger->pluck('business_date')->all())->toBe($dates)
        ->and($history->pluck('evaluated_on')->all())->toBe($dates)
        ->and($history->pluck('new_level')->all())->toBe(array_map(fn ($n) => $n === 4 ? 'VIP' : 'Normal', $suns))
        ->and(DB::table('travel_day_facts')->orderBy('id')->get()->toJson())->toBe($facts)
        ->and(DB::table('bookings')->get()->toJson())->toBe($booking)
        ->and(DB::table('payments')->count())->toBe(0)->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('booking_participants')->value('own_reward_rate'))->toBeNull();
    foreach ($history as $i => $h) {
        expect(CarbonImmutable::parse($h->effective_at)->equalTo(BusinessDate::parse($dates[$i])->midnightUtc()))->toBeTrue()
            ->and($h->recorded_at)->toContain('2026-10-05')
            ->and($ledger[$i]->membership_history_id)->toBe($h->id)->and($ledger[$i]->source_travel_day_fact_id)->not->toBeNull();
    }
})->with([[0, ['2026-10-01'], [2]], [11, ['2026-10-01'], [4]], [12, ['2026-10-01'], [4]], [10, ['2026-10-03', '2026-10-01', '2026-10-02'], [2, 4, 4]]]);

it('replays without changing facts histories ledger audit or outbox even with a fresh request key', function () {
    ($this->prepare)(['2026-10-01', '2026-10-02', '2026-10-03'], 10);
    $op = s7bOp($this->admin);
    $result = $this->service->settleParticipant($op, ($this->settlement)());
    $before = [];
    foreach (['travel_day_facts', 'membership_history', 'sun_transactions', 'audit_logs', 'notifications'] as $table) {
        $before[$table] = DB::table($table)->count();
    }
    expect($this->service->settleParticipant($op, ($this->settlement)()))->toEqual($result)
        ->and($this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toEqual($result);
    expect(fn () => $this->service->settleParticipant($op, new ParticipantSettlement($this->participant, 'different', 'Verified settlement')))
        ->toThrow(ApplicationError::class, 'idempotency_conflict');
    foreach ($before as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
});

it('refuses unconfirmed and NoShow participants', function (bool $noShow) {
    if ($noShow) {
        ($this->start)();
        $this->service->confirmParticipant(s7bOp($this->admin), new ParticipantConfirmation($this->participant, 'NoShow', [], 'absent', 'Verified absence'));
    }
    expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(ApplicationError::class, 'unconfirmed_settlement_evidence');
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0);
})->with([false, true]);

it('refuses an extra canonical date not present in the original confirmation', function () {
    ($this->prepare)();
    s7bInsert('travel_day_facts', ['customer_id' => $this->customer, 'participant_id' => $this->participant, 'travel_date' => '2026-10-02',
        'source_type' => 'system_trip', 'source_reference' => 'extra', 'source_key' => 'extra', 'verified_by' => $this->admin, 'verified_at' => '2026-10-05', 'validity_status' => 'Valid']);
    expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(ApplicationError::class, 'contradictory_settlement_evidence');
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('booking_participants')->value('settlement_status'))->toBe('Pending');
});

it('preserves Manual VIP business-date boundaries in actual Own settlement', function (string $authorized, string $start, ?string $revoked, array $expected, int $prior) {
    ($this->prepare)(['2026-10-01', '2026-10-02', '2026-10-03'], $prior);
    $grant = s7bInsert('manual_vip_grants', ['customer_id' => $this->customer, 'granted_by' => $this->admin, 'granted_at' => $authorized,
        'effective_from' => BusinessDate::parse($start)->midnightUtc(), 'expires_at' => BusinessDate::parse($start)->shiftMonths(12)->midnightUtc(),
        'reason' => 'Verified grant', 'source_key' => (string) Str::uuid(), 'revoked_at' => $revoked, 'revoked_by' => $revoked ? $this->admin : null, 'revocation_reason' => $revoked ? 'Authorized withdrawal' : null]);
    if ($revoked !== null) {
        s7bInsert('audit_logs', ['entity_type' => 'ManualVipGrant', 'entity_id' => $grant, 'action' => 'manual-vip.withdrawal', 'actor_kind' => 'Operator',
            'performed_by' => $this->admin, 'performed_at' => $revoked, 'reason' => 'Authorized withdrawal', 'operation_key' => (string) Str::uuid(),
            'after_values' => json_encode(['revoked_at' => $revoked, 'effective_business_date' => null, 'authorization_reference' => 'verified'])]);
    }
    $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)());
    expect(DB::table('sun_transactions')->orderBy('business_date')->pluck('signed_suns')->all())->toBe($expected);
})->with([
    ['2026-09-30T00:00Z', '2026-10-01', null, [4, 4, 4], 0],
    ['2026-10-01T00:00Z', '2026-10-01', null, [2, 4, 4], 0],
    ['2026-09-29T00:00Z', '2026-09-30', '2026-10-01T00:00Z', [4, 2, 2], 0],
    ['2025-09-30T00:00Z', '2025-10-01', null, [2, 2, 2], 0],
    ['2026-09-30T00:00Z', '2026-10-01', null, [4, 4, 4], 10],
]);

it('keeps P01 and uncertain Active evidence on review with no guessed rewards', function (string $registered, string $status, string $reason) {
    DB::table('customers')->update(['registered_at' => $registered, 'member_status' => $status]);
    ($this->prepare)(['2026-10-01', '2026-10-02']);
    $op = s7bOp($this->admin);
    $result = $this->service->settleParticipant($op, ($this->settlement)());
    expect($result->status)->toBe('NeedsReview')->and($result->reason)->toBe($reason)
        ->and($this->service->settleParticipant($op, ($this->settlement)()))->toEqual($result)
        ->and(DB::table('booking_participants')->value('own_eligibility_outcome'))->toBe('PendingDecision')
        ->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0);
})->with([['2026-10-01', 'Active', 'P01_registration_during_travel'], ['2026-01-01', 'Inactive', 'own_eligibility_requires_review']]);

it('records Guest qualification with explicit zero Own and no retroactive award', function () {
    DB::table('customers')->update(['registered_at' => null, 'member_status' => null]);
    ($this->prepare)();
    $result = $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)());
    expect($result->own_suns)->toBe(0)->and($result->status)->toBe('Succeeded')
        ->and(DB::table('membership_history')->count())->toBe(1)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('booking_participants')->value('own_eligibility_outcome'))->toBe('Ineligible');
});

it('uses existing referral evidence and the final factual bonus date without enabling production', function (?bool $enabled) {
    config(['referrals.enabled' => $enabled, 'referrals.activation_date' => '2026-10-01', 'referrals.approval_reference' => $enabled === null ? null : 'explicit-test-approval']);
    $a = s7bInsert('customers', ['display_name' => 'A', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    app(ReferralService::class)->establish(s7bOp($this->admin), new RelationshipEvidence($this->customer, $a, 'original relationship', 'verified', CarbonImmutable::parse('2026-09-01')));
    $history = DB::table('referral_relationship_history')->value('id');
    $this->service = app(TravelCompletionService::class);
    ($this->prepare)(['2026-10-01', '2026-10-02', '2026-10-03']);
    $first = new FirstEvidence($this->customer, 'FirstConfirmed', 'independent prior-history review', 'Confirmed no earlier qualifying trip', BusinessDate::parse('2026-10-03'), $this->participant);
    if ($enabled === null) {
        expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)($history, $first)))->toThrow(ApplicationError::class, 'referral_activation_requires_review');
        expect(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('customers')->where('id', $this->customer)->value('first_qualifying_state'))->toBeNull()
            ->and(DB::table('sun_transactions')->count())->toBe(0);
    } else {
        $result = $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)($history, $first));
        expect($result->status)->toBe('Succeeded')->and(DB::table('referral_reward_events')->value('event_business_date'))->toBe('2026-10-03')
            ->and(DB::table('referral_bonus_days')->count())->toBe($enabled ? 1 : 0)
            ->and(DB::table('sun_transactions')->where('transaction_type', 'referral_travel_reward')->count())->toBe($enabled ? 1 : 0);
        if ($enabled) {
            expect(DB::table('referral_bonus_days')->value('effective_date'))->toBe('2026-10-03');
        }
    }
})->with([true, false, null]);

it('rolls back intermediate daily evidence ledger audit and outbox on late failure', function (string $failure) {
    ($this->prepare)(['2026-10-01', '2026-10-02', '2026-10-03'], 10);
    $before = [];
    foreach (['booking_participants', 'travel_day_facts', 'membership_history', 'sun_transactions', 'audit_logs', 'notifications'] as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }
    $table = $failure === 'second-day' ? 'sun_transactions' : ($failure === 'audit' ? 'audit_logs' : 'notifications');
    $condition = match ($failure) {
        'second-day' => "NEW.business_date='2026-10-02'::date",
        'audit' => "NEW.action='travel.participant-settled'",
        default => "NEW.notification_type='travel.participant-settled'",
    };
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s7b_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF {$condition} THEN RAISE EXCEPTION 'late failure'; END IF; RETURN NEW; END $$");
    $owner->statement("CREATE TRIGGER s7b_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s7b_fail()");
    try {
        expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(QueryException::class, 'late failure');
        foreach ($before as $name => $rows) {
            expect(DB::table($name)->orderBy('id')->get()->toJson())->toBe($rows);
        }
    } finally {
        $owner->statement("DROP TRIGGER s7b_fail ON public.{$table}");
        $owner->statement('DROP FUNCTION public.s7b_fail()');
    }
})->with(['second-day', 'audit', 'outbox']);

it('serializes same-participant settlements and safely replays or rejects concurrent conflicting intent', function (bool $conflict) {
    ($this->prepare)(['2026-10-01', '2026-10-03']);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('booking_participants')->where('id', $this->participant)->lockForUpdate()->first();
    $workers = [];
    $key = (string) Str::uuid();
    try {
        foreach ([0, 1] as $i) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/S7SettlementWorker.php')], base_path(),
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
            ->and(DB::table('audit_logs')->where('action', 'travel.participant-settled')->count())->toBe(1)
            ->and(DB::table('notifications')->where('notification_type', 'travel.participant-settled')->count())->toBe(1)
            ->and(DB::table('sun_transactions')->count())->toBe(2)
            ->and(DB::table('membership_history')->count())->toBe(2)
            ->and(DB::table('sun_transactions')->distinct()->count('source_travel_day_fact_id'))->toBe(2)
            ->and(DB::table('booking_participants')->value('settlement_status'))->toBe('Succeeded');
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

it('persists a dated history then its Own output before persisting the next daily history', function () {
    ($this->prepare)(['2026-10-03', '2026-10-01', '2026-10-02'], 10);
    $owner = DB::connection('pgsql');
    $owner->statement(<<<'SQL'
CREATE FUNCTION public.s7b_order() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.change_type='daily_evaluation' AND NEW.evaluated_on>'2026-10-01'::date AND NOT EXISTS (
 SELECT 1 FROM public.sun_transactions WHERE customer_id=NEW.customer_id AND business_date=NEW.evaluated_on-1 AND transaction_type='own_travel_reward') THEN
 RAISE EXCEPTION 'previous factual date must have its output first'; END IF;
 RETURN NEW;
END $$
SQL);
    $owner->statement('CREATE TRIGGER s7b_order BEFORE INSERT ON public.membership_history FOR EACH ROW EXECUTE FUNCTION public.s7b_order()');
    try {
        expect($this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)())->own_suns)->toBe(10);
    } finally {
        $owner->statement('DROP TRIGGER s7b_order ON public.membership_history');
        $owner->statement('DROP FUNCTION public.s7b_order()');
    }
});

it('rolls back referral first evidence bonus and credits when a later Own output fails', function () {
    config(['referrals.enabled' => true, 'referrals.activation_date' => '2026-10-01', 'referrals.approval_reference' => 'explicit-test-approval']);
    $a = s7bInsert('customers', ['display_name' => 'A', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    app(ReferralService::class)->establish(s7bOp($this->admin), new RelationshipEvidence($this->customer, $a, 'source', 'verified', CarbonImmutable::parse('2026-09-01')));
    $history = DB::table('referral_relationship_history')->value('id');
    $this->service = app(TravelCompletionService::class);
    ($this->prepare)(['2026-10-01', '2026-10-02']);
    $before = [];
    foreach (['customers', 'booking_participants', 'membership_history', 'sun_transactions', 'referral_reward_events', 'referral_bonus_days', 'audit_logs', 'notifications'] as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE FUNCTION public.s7b_referral_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.transaction_type='own_travel_reward' AND NEW.business_date='2026-10-02'::date THEN RAISE EXCEPTION 'late Own failure'; END IF; RETURN NEW; END $$");
    $owner->statement('CREATE TRIGGER s7b_referral_fail BEFORE INSERT ON public.sun_transactions FOR EACH ROW EXECUTE FUNCTION public.s7b_referral_fail()');
    try {
        $first = new FirstEvidence($this->customer, 'FirstConfirmed', 'independent review', 'No prior qualifying trips', BusinessDate::parse('2026-10-02'), $this->participant);
        expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)($history, $first)))->toThrow(QueryException::class, 'late Own failure');
        foreach ($before as $name => $rows) {
            expect(DB::table($name)->orderBy('id')->get()->toJson())->toBe($rows);
        }
    } finally {
        $owner->statement('DROP TRIGGER s7b_referral_fail ON public.sun_transactions');
        $owner->statement('DROP FUNCTION public.s7b_referral_fail()');
    }
});

it('refuses to reprice an existing legacy Own settlement and preserves its immutable output', function () {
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
        s7bInsert('sun_transactions', ['customer_id' => $this->customer, 'transaction_type' => 'own_travel_reward', 'signed_suns' => 2,
            'source_booking_id' => $this->booking, 'source_participant_id' => $this->participant, 'membership_level_snapshot' => 'Normal', 'reward_rate' => 2,
            'reward_rule_version' => 'legacy-v1', 'business_date' => '2026-10-01', 'posted_at' => '2026-10-05', 'source_key' => 'own:'.$this->participant,
            'operation_key' => 'legacy-operation']);
    });
    DB::setDefaultConnection('pgsql');
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    $before = DB::table('sun_transactions')->get()->toJson();
    expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(ApplicationError::class, 'existing_settlement_requires_review');
    expect(DB::table('sun_transactions')->get()->toJson())->toBe($before)->and(DB::table('membership_history')->count())->toBe(0);
});

it('refuses corrected completion precision that no longer matches the original Phase A evidence', function () {
    ($this->prepare)();
    DB::transaction(function () {
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $before = DB::selectOne('SELECT to_jsonb(p) AS value FROM booking_participants p WHERE id=?', [$this->participant])->value;
        DB::table('booking_participants')->where('id', $this->participant)->update(['actual_completed_at' => '2026-10-01T03:00Z']);
        $after = DB::selectOne('SELECT to_jsonb(p) AS value FROM booking_participants p WHERE id=?', [$this->participant])->value;
        s7bInsert('audit_logs', ['entity_type' => 'BookingParticipant', 'entity_id' => $this->participant, 'action' => 'test.approved-correction',
            'actor_kind' => 'Operator', 'performed_by' => $this->admin, 'performed_at' => '2026-10-05', 'reason' => 'Fixture correction evidence',
            'operation_key' => (string) Str::uuid(), 'before_values' => $before, 'after_values' => $after]);
    });
    expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(ApplicationError::class, 'contradictory_settlement_evidence');
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0);
});

it('enforces settlement authority and one outer owner', function () {
    ($this->prepare)();
    DB::beginTransaction();
    try {
        expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(LogicException::class, 'exactly one owner');
    } finally {
        DB::rollBack();
    }
    DB::table('operators')->where('id', $this->admin)->update(['role_reference' => 'Operator']);
    expect(fn () => $this->service->settleParticipant(s7bOp($this->admin), ($this->settlement)()))->toThrow(ApplicationError::class, 'forbidden');
    expect(DB::table('sun_transactions')->count())->toBe(0);
});
