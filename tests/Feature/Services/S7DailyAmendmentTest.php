<?php

use App\Enums\AuditActorKind;
use App\Enums\ValidityStatus;
use App\Models\BookingParticipant;
use App\Models\MembershipHistory;
use App\Models\SunTransaction;
use App\Models\TravelDayFact;
use App\Services\HistoricalTravelService;
use App\Services\LittleSunService;
use App\Services\MembershipService;
use App\Support\Financial\FinancialContext;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('s7-amendment');

function s7aInsert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S7 amendment requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->db = DB::connection();
    $this->admin = s7aInsert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->customer = s7aInsert('customers', ['display_name' => 'Traveler', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $tour = s7aInsert('tours', ['title' => 'Daily evidence']);
    $this->departure = s7aInsert('departures', ['tour_id' => $tour, 'starts_at' => '2026-09-23T20:00Z', 'ends_at' => '2026-09-26T04:00Z', 'start_date' => '2026-09-24', 'end_date' => '2026-09-26', 'status' => 'InProgress']);
    $this->booking = s7aInsert('bookings', ['departure_id' => $this->departure, 'booker_customer_id' => $this->customer, 'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    $this->participant = s7aInsert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => $this->customer, 'participant_identity_snapshot' => 'Verified member',
        'travel_status' => 'Travelled', 'status_recorded_at' => '2026-09-28', 'status_recorded_by' => $this->admin,
        'actual_completed_on' => '2026-09-26', 'completion_confirmed_at' => '2026-09-28', 'completion_confirmed_by' => $this->admin,
        'completion_source_key' => 'completion:'.$this->booking, 'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '0.00', 'cash_amount' => '100.00',
        'suns_used_total' => 0, 'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    foreach (range(1, 10) as $day) {
        s7aInsert('travel_day_facts', ['customer_id' => $this->customer, 'travel_date' => sprintf('2026-09-%02d', $day), 'source_type' => 'historical_import',
            'source_reference' => 'history', 'source_key' => (string) Str::uuid(), 'source_note' => 'Reliable original history', 'imported_at' => '2026-09-20',
            'verified_by' => $this->admin, 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
    }
    $this->facts = [];
    foreach (['2026-09-24', '2026-09-25', '2026-09-26'] as $date) {
        $this->facts[] = s7aInsert('travel_day_facts', ['customer_id' => $this->customer, 'participant_id' => $this->participant, 'travel_date' => $date,
            'source_type' => 'system_trip', 'source_reference' => 'completion:'.$this->booking, 'source_key' => $this->participant.':'.$date,
            'verified_by' => $this->admin, 'verified_at' => '2026-09-28', 'validity_status' => 'Valid']);
    }
    $this->clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-09-30T00:00Z');
        }
    };
    $this->op = fn (?string $key = null) => new OperationContext($key ?? (string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $this->admin), 'own-daily-v1', new JsonObject((object) []), $this->clock);
    $this->membership = app(MembershipService::class);
    $this->suns = app(LittleSunService::class);
    $this->run = function (Closure $work, ?OperationContext $op = null) {
        return (new Transactions($this->db))->run($op ?? ($this->op)(), function ($scope) use ($work) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$this->booking], [$this->customer]);

            return $work($scope, $locks, new OperationIds);
        });
    };
    // Test orchestration only: the production TravelCompletionService remains unimplemented.
    $this->settle = function (?OperationContext $op = null, bool $fail = false, int $limit = 3) {
        return ($this->run)(function ($scope, $locks, $ids) use ($fail, $limit) {
            $history = [];
            foreach ($this->facts as $fact) {
                $history[] = $this->membership->recordDailyInTransaction($scope, $locks, $fact, $ids);
            }
            if (DB::table('booking_participants')->where('id', $this->participant)->value('own_settled_at') === null) {
                DB::table('booking_participants')->where('id', $this->participant)->update(['own_reward_rule_version' => 'own-daily-v1',
                    'own_eligibility_outcome' => 'Eligible', 'own_qualifying_travel_days' => 3, 'own_calculated_suns' => array_sum(array_map(fn ($h) => $h->new_level->value === 'VIP' ? 4 : 2, $history))]);
            }
            $outputs = [];
            foreach (array_slice($this->facts, 0, $limit) as $i => $fact) {
                $outputs[] = $this->suns->postOwnDayInTransaction($scope, $locks, $fact, $history[$i]->id, 'completion:'.$this->booking, $ids)->id;
            }
            DB::table('booking_participants')->where('id', $this->participant)->update(['own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']);
            if ($fail) {
                throw new RuntimeException('Simulated owner failure');
            }

            return $outputs;
        }, $op);
    };
});

it('has exactly 23 business entities and 343 post-A7 fields with restrictive daily provenance', function () {
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $m);
    expect($m[1])->toHaveCount(23);
    expect(DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $m[1])->count())->toBe(343);
    foreach (['source_travel_day_fact_id', 'membership_history_id'] as $column) {
        $row = DB::table('information_schema.columns')->where('table_name', 'sun_transactions')->where('column_name', $column)->first();
        expect($row->data_type)->toBe('uuid')->and($row->is_nullable)->toBe('YES');
    }
    $indexes = DB::table('pg_indexes')->where('tablename', 'sun_transactions')->pluck('indexdef', 'indexname');
    foreach (['ux_sun_own_fact_once', 'ux_sun_own_participant_day', 'ux_sun_own_legacy_once'] as $name) {
        expect($indexes[$name])->toContain('UNIQUE');
    }
    expect(isset($indexes['ux_sun_own_once']))->toBeFalse();
});

it('evaluates the eleventh twelfth and thirteenth days through factual D', function () {
    ($this->run)(function ($scope) {
        foreach (['2026-09-24' => [11, 'Normal'], '2026-09-25' => [12, 'VIP'], '2026-09-26' => [13, 'VIP']] as $day => [$count, $level]) {
            $d = $this->membership->membershipAtDate($scope, $this->customer, BusinessDate::parse($day));
            expect($d->actualDays)->toBe($count)->and($d->level)->toBe($level)->and($d->date->value)->toBe($day);
        }
    });
});

it('posts two plus four plus four and preserves dated history and model provenance', function () {
    $ids = ($this->settle)();
    $rows = SunTransaction::orderBy('business_date')->get();
    expect($ids)->toHaveCount(3)->and($rows->pluck('signed_suns')->all())->toBe([2, 4, 4])->and($this->suns->balance(($this->op)()->actor, $this->customer))->toBe('10');
    foreach ($rows as $i => $row) {
        expect($row->sourceTravelDayFact->id)->toBe($this->facts[$i])->and($row->membershipHistory->evaluated_on->format('Y-m-d'))->toBe($row->business_date->format('Y-m-d'))
            ->and($row->membershipHistory->effective_at->setTimezone('Pacific/Auckland')->format('Y-m-d H:i'))->toBe($row->business_date->format('Y-m-d').' 00:00')
            ->and($row->membershipHistory->evaluated_at->format('Y-m-d'))->toBe('2026-09-30')
            ->and($row->membershipHistory->ownRewardTransactions->first()->id)->toBe($row->id)
            ->and(TravelDayFact::find($this->facts[$i])->ownRewardTransaction->id)->toBe($row->id);
    }
    $p = BookingParticipant::find($this->participant);
    expect($p->own_reward_rate)->toBeNull()->and($p->membership_snapshot_at)->toBeNull()->and($p->ownRewardTransactions)->toHaveCount(3)->and($p->ownRewardTransaction)->toBeNull();
});

it('replays the same operation and canonical sources without duplicate amounts or side effects', function () {
    $op = ($this->op)();
    $ids = ($this->settle)($op);
    $before = DB::table('audit_logs')->count();
    expect(($this->settle)($op))->toBe($ids)->and(DB::table('audit_logs')->count())->toBe($before);
    expect(($this->settle)())->toBe($ids)->and(DB::table('sun_transactions')->count())->toBe(3)->and(DB::table('membership_history')->count())->toBe(3)->and(DB::table('notifications')->count())->toBe(3);
});

it('rejects conflicting source intent and does not accept a different history or completion', function () {
    ($this->settle)();
    $h = MembershipHistory::orderBy('evaluated_on')->get();
    expect(fn () => ($this->run)(fn ($scope, $locks, $ids) => $this->suns->postOwnDayInTransaction($scope, $locks, $this->facts[0], $h[1]->id, 'completion:'.$this->booking, $ids)))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => ($this->run)(fn ($scope, $locks, $ids) => $this->suns->postOwnDayInTransaction($scope, $locks, $this->facts[0], $h[0]->id, 'other', $ids)))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('rolls back all daily effects on owner failure or missing deferred output', function (bool $failure) {
    expect(fn () => ($this->settle)(fail: $failure, limit: $failure ? 3 : 2))->toThrow($failure ? RuntimeException::class : PDOException::class);
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
})->with([true, false]);

it('keeps the ledger and membership evidence immutable at runtime', function () {
    $ids = ($this->settle)();
    foreach ([fn () => DB::table('sun_transactions')->where('id', $ids[0])->update(['signed_suns' => 4]), fn () => DB::table('membership_history')->delete(), fn () => DB::statement('ALTER TABLE public.sun_transactions DISABLE TRIGGER ALL')] as $attempt) {
        expect($attempt)->toThrow(QueryException::class);
    }
});

it('preserves posted amounts when the factual date is corrected with same-transaction audit', function () {
    ($this->settle)();
    ($this->run)(function ($scope) {
        $before = ['travel_date' => '2026-09-24', 'correction_reference' => null];
        $after = ['travel_date' => '2026-09-23', 'correction_reference' => 'review-correction'];
        DB::table('travel_day_facts')->where('id', $this->facts[0])->update($after);
        s7aInsert('audit_logs', ['entity_type' => 'TravelDayFact', 'entity_id' => $this->facts[0], 'action' => 'correct', 'actor_kind' => 'Operator', 'performed_by' => $this->admin,
            'performed_at' => '2026-09-30', 'reason' => 'Verified correction; no payout recalculation', 'operation_key' => $scope->operation->operationKey,
            'before_values' => json_encode($before), 'after_values' => json_encode($after)]);
    });
    expect(SunTransaction::where('source_travel_day_fact_id', $this->facts[0])->first()->business_date->format('Y-m-d'))->toBe('2026-09-24');
    expect(fn () => ($this->settle)())->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect($this->suns->balance(($this->op)()->actor, $this->customer))->toBe('10');
});

it('uses approved manual grant business dates and explicit withdrawal evidence', function (string $authorized, string $start, ?string $revoked, ?string $explicit, string $date, string $expected) {
    $grant = s7aInsert('manual_vip_grants', ['customer_id' => $this->customer, 'granted_by' => $this->admin, 'granted_at' => $authorized,
        'effective_from' => BusinessDate::parse($start)->midnightUtc(), 'expires_at' => BusinessDate::parse($start)->shiftMonths(12)->midnightUtc(),
        'reason' => 'Verified grant', 'source_key' => (string) Str::uuid(), 'revoked_at' => $revoked, 'revoked_by' => $revoked ? $this->admin : null, 'revocation_reason' => $revoked ? 'Verified withdrawal' : null]);
    if ($revoked !== null) {
        s7aInsert('audit_logs', ['entity_type' => 'ManualVipGrant', 'entity_id' => $grant, 'action' => 'manual-vip.withdrawal', 'actor_kind' => 'Operator', 'performed_by' => $this->admin,
            'performed_at' => $revoked, 'reason' => 'Previously authorized effective date', 'operation_key' => (string) Str::uuid(),
            'after_values' => json_encode(['revoked_at' => $revoked, 'effective_business_date' => $explicit, 'authorization_reference' => 'approved/date'])]);
    }
    ($this->run)(function ($scope) use ($date, $expected) {
        expect($this->membership->membershipAtDate($scope, $this->customer, BusinessDate::parse($date))->level)->toBe($expected);
    });
})->with([
    ['2026-09-19T01:00Z', '2026-09-20', null, null, '2026-09-20', 'VIP'],
    ['2026-09-20T01:00Z', '2026-09-20', null, null, '2026-09-20', 'Normal'],
    ['2026-09-20T01:00Z', '2026-09-20', null, null, '2026-09-21', 'VIP'],
    ['2026-09-18T01:00Z', '2026-09-19', '2026-09-20T01:00Z', null, '2026-09-20', 'VIP'],
    ['2026-09-18T01:00Z', '2026-09-19', '2026-09-20T01:00Z', null, '2026-09-21', 'Normal'],
    ['2026-09-18T01:00Z', '2026-09-19', '2026-09-20T01:00Z', '2026-09-20', '2026-09-20', 'Normal'],
    ['2025-09-19T01:00Z', '2025-09-20', null, null, '2026-09-20', 'Normal'],
]);

it('retains manual precedence while rolling membership independently reaches VIP', function () {
    s7aInsert('manual_vip_grants', ['customer_id' => $this->customer, 'granted_by' => $this->admin, 'granted_at' => '2026-09-20',
        'effective_from' => BusinessDate::parse('2026-09-21')->midnightUtc(), 'expires_at' => BusinessDate::parse('2027-09-21')->midnightUtc(), 'reason' => 'Grant', 'source_key' => (string) Str::uuid()]);
    ($this->settle)();
    $h = MembershipHistory::orderBy('evaluated_on')->get();
    expect($h->pluck('rolling_level')->map(fn ($v) => $v->value)->all())->toBe(['Normal', 'VIP', 'VIP']);
    expect($h->pluck('qualification_source')->map(fn ($v) => $v->value)->all())->toBe(['manual_grant', 'manual_grant', 'manual_grant']);
    expect(SunTransaction::sum('signed_suns'))->toBe(12);
});

it('refuses populated rollback instead of discarding daily history', function () {
    ($this->settle)();
    $migration = require database_path('migrations/2026_09_25_080049_grant_daily_membership_runtime_helpers.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Refusing populated');
});

it('rebuilds the amendment around preserved legacy Own sources and supports legacy replay only', function () {
    DB::setDefaultConnection('pgsql');
    // Remove A7, both S8 layers and all three S7 layers before testing legacy replay.
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--step' => 6, '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    DB::table('booking_participants')->where('id', $this->participant)->update([
        'registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'Normal',
        'membership_snapshot_at' => '2026-09-23T20:00Z', 'snapshot_qualification_source' => 'rolling',
        'own_reward_rate' => 2, 'own_reward_rule_version' => 'frozen-v1', 'own_qualifying_travel_days' => 3, 'own_calculated_suns' => 6, 'own_eligibility_outcome' => 'Eligible',
    ]);
    $intent = ['participant_id' => $this->participant, 'completion_source' => 'completion:'.$this->booking];
    $legacy = s7aInsert('sun_transactions', ['customer_id' => $this->customer, 'transaction_type' => 'own_travel_reward', 'signed_suns' => 6,
        'source_booking_id' => $this->booking, 'source_participant_id' => $this->participant, 'membership_level_snapshot' => 'Normal', 'reward_rate' => 2,
        'reward_rule_version' => 'frozen-v1', 'business_date' => '2026-09-26', 'source_key' => 'own:'.$this->participant, 'operation_key' => 'legacy-operation']);
    s7aInsert('audit_logs', ['entity_type' => 'SunTransaction', 'entity_id' => $legacy, 'action' => 'suns.source', 'actor_kind' => 'Operator', 'performed_by' => $this->admin,
        'performed_at' => '2026-09-28', 'reason' => 'Original source', 'operation_key' => 'legacy-operation', 'after_values' => json_encode(['intent' => $intent])]);
    DB::table('booking_participants')->where('id', $this->participant)->update(['own_settled_at' => '2026-09-28']);
    $before = (array) DB::table('sun_transactions')->where('id', $legacy)->first();
    DB::setDefaultConnection('pgsql');
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    expect((array) DB::table('sun_transactions')->where('id', $legacy)->first())->toBe($before + ['source_travel_day_fact_id' => null, 'membership_history_id' => null]);
    $result = ($this->run)(fn ($scope, $locks, $ids) => $this->suns->postOwnInTransaction($scope, $locks, $this->participant, 'completion:'.$this->booking, $ids));
    expect($result->id)->toBe($legacy)->and($result->signed_suns)->toBe(6);
    expect(fn () => ($this->settle)())->toThrow(ApplicationError::class, 'invalid_daily_reward_evidence');
    expect(DB::table('sun_transactions')->count())->toBe(1);
});

it('includes direct daily provenance in audited correction review without recalculation', function () {
    $outputs = ($this->settle)();
    app(HistoricalTravelService::class)->correctCanonicalFact(($this->op)(), $this->facts[0], BusinessDate::parse('2026-09-23'), $this->participant,
        ValidityStatus::Valid, 'Verified original date', 'Correct factual chronology');
    $audit = DB::table('audit_logs')->where('action', 'history.fact-correction')->first();
    $impact = json_decode($audit->after_values)->review_impacts;
    expect($impact->ledger_ids)->toContain($outputs[0])->and($impact->membership_history_ids)->toHaveCount(3)
        ->and($impact->requires_review)->toBeTrue()->and($this->suns->balance(($this->op)()->actor, $this->customer))->toBe('10');
});

it('retains rolling month-end leap-year boundaries and expiry for historical dated queries', function (string $date, string $lower) {
    // A separate historical Customer ensures no unrelated September facts enter this window.
    $customer = s7aInsert('customers', ['display_name' => 'Historical window']);
    $inside = BusinessDate::parse($lower)->midnightUtc()->setTimezone('Pacific/Auckland')->addDay();
    foreach (range(0, 11) as $offset) {
        s7aInsert('travel_day_facts', ['customer_id' => $customer, 'travel_date' => $inside->addDays($offset - 1)->format('Y-m-d'), 'source_type' => 'historical_import',
            'source_reference' => 'verified history', 'source_key' => (string) Str::uuid(), 'source_note' => 'Historical evidence', 'imported_at' => '2026-09-29',
            'verified_by' => $this->admin, 'verified_at' => '2026-09-29', 'validity_status' => 'Valid']);
    }
    ($this->run)(function ($scope) use ($customer, $date, $lower) {
        $decision = $this->membership->membershipAtDate($scope, $customer, BusinessDate::parse($date));
        expect($decision->lower->value)->toBe($lower)->and($decision->actualDays)->toBe(11)->and($decision->level)->toBe('Normal');
    });
})->with([['2024-02-29', '2023-02-28'], ['2025-02-28', '2024-02-28'], ['2026-03-31', '2025-03-31']]);

it('serializes competing daily settlement and reuses sources after the owner commits', function () {
    config(['database.connections.s7_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s7_competitor');
    $other->statement("SET lock_timeout = '100ms'");
    $observed = false;
    DB::listen(function ($query) use ($other, &$observed) {
        if (! $observed && $query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "sun_transactions"')) {
            $observed = true;
            expect(fn () => (new Transactions($other))->run(($this->op)(), fn ($scope) => app(FinancialContext::class)->lockSet($scope, [$this->booking], [$this->customer])))
                ->toThrow(QueryException::class, '55P03');
        }
    });
    try {
        $first = ($this->settle)();
        expect($observed)->toBeTrue()->and(($this->settle)())->toBe($first)->and(SunTransaction::count())->toBe(3);
    } finally {
        DB::purge('s7_competitor');
    }
});

it('rejects duplicate canonical source output before completion can commit', function () {
    expect(fn () => ($this->run)(function ($scope, $locks, $ids) {
        $h = $this->membership->recordDailyInTransaction($scope, $locks, $this->facts[0], $ids);
        DB::table('booking_participants')->where('id', $this->participant)->update(['own_reward_rule_version' => 'own-daily-v1',
            'own_eligibility_outcome' => 'Eligible', 'own_qualifying_travel_days' => 3, 'own_calculated_suns' => 10]);
        $entry = $this->suns->postOwnDayInTransaction($scope, $locks, $this->facts[0], $h->id, 'completion:'.$this->booking, $ids);
        $row = (array) DB::table('sun_transactions')->where('id', $entry->id)->first();
        DB::table('sun_transactions')->insert(array_replace($row, ['id' => (string) Str::uuid(), 'source_key' => 'duplicate', 'operation_key' => 'other']));
    }))->toThrow(QueryException::class, '23505');
    expect(SunTransaction::count())->toBe(0)->and(MembershipHistory::count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
});

it('rejects unsupported daily evidence without ledger effects', function (string $case) {
    expect(fn () => ($this->run)(function ($scope, $locks, $ids) use ($case) {
        $h = $this->membership->recordDailyInTransaction($scope, $locks, $this->facts[0], $ids);
        DB::table('booking_participants')->where('id', $this->participant)->update(['own_reward_rule_version' => 'own-daily-v1',
            'own_eligibility_outcome' => 'Eligible', 'own_qualifying_travel_days' => 3, 'own_calculated_suns' => 10]);
        $fact = $case === 'wrong-history-day' ? $this->facts[1] : $this->facts[0];
        $source = $case === 'wrong-completion' ? 'unsupported-completion' : 'completion:'.$this->booking;
        $this->suns->postOwnDayInTransaction($scope, $locks, $fact, $h->id, $source, $ids);
    }))->toThrow(ApplicationError::class, 'invalid_daily_reward_evidence');
    expect(SunTransaction::count())->toBe(0)->and(MembershipHistory::count())->toBe(0);
})->with(['wrong-history-day', 'wrong-completion']);

it('refuses to guess ambiguous legacy withdrawal evidence', function () {
    s7aInsert('manual_vip_grants', ['customer_id' => $this->customer, 'granted_by' => $this->admin, 'granted_at' => '2026-09-18',
        'effective_from' => BusinessDate::parse('2026-09-19')->midnightUtc(), 'expires_at' => BusinessDate::parse('2027-09-19')->midnightUtc(),
        'reason' => 'Old grant', 'source_key' => (string) Str::uuid(), 'revoked_at' => '2026-09-20', 'revoked_by' => $this->admin, 'revocation_reason' => 'Unspecified old withdrawal evidence']);
    expect(fn () => ($this->run)(fn ($scope) => $this->membership->membershipAtDate($scope, $this->customer, BusinessDate::parse('2026-09-20'))))
        ->toThrow(QueryException::class, 'Ambiguous withdrawal date evidence');
    expect(MembershipHistory::count())->toBe(0)->and(SunTransaction::count())->toBe(0);
});

it('records Guest qualification without fabricating Active status or reward entitlement', function () {
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => null, 'member_status' => null]);
    $history = ($this->run)(fn ($scope, $locks, $ids) => $this->membership->recordDailyInTransaction($scope, $locks, $this->facts[1], $ids));
    expect($history->new_level->value)->toBe('VIP')->and($history->new_member_status)->toBeNull()
        ->and(DB::table('customers')->value('member_status'))->toBeNull();
    expect(fn () => ($this->run)(function ($scope, $locks, $ids) use ($history) {
        DB::table('booking_participants')->where('id', $this->participant)->update(['own_reward_rule_version' => 'own-daily-v1',
            'own_eligibility_outcome' => 'Eligible', 'own_qualifying_travel_days' => 3, 'own_calculated_suns' => 10]);
        $this->suns->postOwnDayInTransaction($scope, $locks, $this->facts[1], $history->id, 'completion:'.$this->booking, $ids);
    }))->toThrow(ApplicationError::class, 'invalid_daily_reward_evidence');
    expect(SunTransaction::count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
});

it('grants only read-helper execution without runtime schema or ledger mutation powers', function () {
    expect(DB::selectOne("SELECT has_schema_privilege(current_user,'daily_membership','USAGE') AS allowed")->allowed)->toBeTrue();
    expect(DB::selectOne("SELECT has_schema_privilege(current_user,'daily_membership','CREATE') AS allowed")->allowed)->toBeFalse();
    $functions = DB::select("SELECT p.proname, p.prosecdef, pg_get_userbyid(p.proowner) AS owner, has_function_privilege(current_user,p.oid,'EXECUTE') AS executable FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='daily_membership'");
    expect($functions)->toHaveCount(4);
    foreach ($functions as $function) {
        expect($function->prosecdef)->toBeFalse()->and($function->owner)->toBe(config('schema-privileges.owner_role'))
            ->and($function->executable)->toBe(in_array($function->proname, ['manual_vip_covers_date', 'manual_vip_withdrawal_date'], true));
    }
    foreach (['source_travel_day_fact_id', 'membership_history_id'] as $column) {
        expect(DB::selectOne("SELECT has_column_privilege(current_user,'sun_transactions',?,'INSERT') AS allowed", [$column])->allowed)->toBeTrue();
        expect(DB::selectOne("SELECT has_column_privilege(current_user,'sun_transactions',?,'UPDATE') AS allowed", [$column])->allowed)->toBeFalse();
    }
});
