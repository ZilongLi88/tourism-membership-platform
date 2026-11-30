<?php

use App\Enums\AuditActorKind;
use App\Services\ManualVipGrantService;
use App\Services\ReferralService;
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
use App\Support\Services\PostgresLocks;
use App\Support\Services\Transactions;
use App\Support\Suns\SunAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('services', 's4');

function s4Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s4Travel(string $customer, string $operator, string $date): array
{
    $tour = s4Insert('tours', ['title' => 'Referral fixture']);
    $departure = s4Insert('departures', ['tour_id' => $tour, 'start_date' => '2026-09-29', 'end_date' => $date, 'starts_at' => BusinessDate::parse('2026-09-29')->midnightUtc(), 'ends_at' => BusinessDate::parse($date)->midnightUtc()->addHours(12), 'status' => 'Published']);
    $booking = s4Insert('bookings', ['departure_id' => $departure, 'booker_customer_id' => $customer, 'status' => 'Pending']);
    $participant = s4Insert('booking_participants', ['booking_id' => $booking, 'customer_id' => $customer,
        'participant_identity_snapshot' => 'Guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '0.00', 'cash_amount' => '100.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    DB::table('booking_participants')->where('id', $participant)->update(['travel_status' => 'Travelled', 'actual_completed_on' => $date,
        'completion_confirmed_at' => '2026-10-03', 'completion_confirmed_by' => $operator, 'completion_source_key' => 'completion:'.$participant]);
    foreach (array_unique(['2026-09-29', $date]) as $day) {
        s4Insert('travel_day_facts', ['customer_id' => $customer, 'participant_id' => $participant, 'travel_date' => $day,
            'source_type' => 'system_trip', 'source_reference' => 'attendance', 'source_key' => $participant.':'.$day,
            'verified_by' => $operator, 'verified_at' => '2026-10-03', 'validity_status' => 'Valid']);
    }

    return compact('booking', 'participant', 'departure');
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S4 requires isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->db = DB::connection();
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    $this->operator = s4Insert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->a = s4Insert('customers', ['display_name' => 'A', 'created_at' => '2026-01-01', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->b = s4Insert('customers', ['display_name' => 'Guest B']);
    $this->clock = new class implements Clock
    {
        public CarbonImmutable $at;

        public function __construct()
        {
            $this->at = CarbonImmutable::parse('2026-10-04T00:00Z');
        }

        public function now(): CarbonImmutable
        {
            return $this->at;
        }
    };
    $this->actor = new ActorContext(AuditActorKind::Operator, $this->operator);
    $this->op = fn (?string $key = null) => new OperationContext($key ?? (string) Str::uuid(), $this->actor, 'referral-v1', new JsonObject((object) []), $this->clock);
    config(['referrals.enabled' => true, 'referrals.activation_date' => '2026-10-01', 'referrals.approval_reference' => 'verified-deployment-approval']);
    $this->command = fn (?string $a = null) => new RelationshipEvidence($this->b, $a ?? $this->a, 'explicit:B', 'Verified explicit Guest entry', CarbonImmutable::parse('2026-09-01'));
    $this->root = app(ReferralService::class)->establish(($this->op)(), ($this->command)());
    $this->historyId = DB::table('referral_relationship_history')->value('id');
    $this->settle = function (array $f, ?OperationContext $op = null, bool $first = true) {
        $ids = new OperationIds;

        return (new Transactions($this->db))->run($op ?? ($this->op)(), function ($scope) use ($f, $first, $ids) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$f['booking']], [$this->a, $this->b], [$this->root->id]);
            $service = app(ReferralService::class);
            if ($first) {
                $date = DB::table('booking_participants')->where('id', $f['participant'])->value('actual_completed_on');
                $service->recordFirstEvidenceInTransaction($scope, new FirstEvidence($this->b, 'FirstConfirmed', 'verified-prior-register', 'Prior history checked; first actual completion', BusinessDate::parse($date), $f['participant']), $ids, $locks);
            }

            return $service->settleInTransaction($scope, $locks, $this->historyId, $f['participant'], $ids);
        });
    };
});

it('uses inclusive factual activation dates including a trip starting before activation', function (string $date, bool $eligible) {
    $f = s4Travel($this->b, $this->operator, $date);
    $event = ($this->settle)($f);
    expect($event->event_business_date->format('Y-m-d'))->toBe($date)
        ->and($event->eligibility_outcome->value)->toBe($eligible ? 'Eligible' : 'Ineligible')
        ->and($event->processing_status->value)->toBe('Succeeded')
        ->and(DB::table('sun_transactions')->count())->toBe($eligible ? 1 : 0)
        ->and(DB::table('referral_bonus_days')->count())->toBe($eligible ? 1 : 0)
        ->and(DB::table('customers')->where('id', $this->b)->value('first_qualifying_completed_on'))->toBe($date);
    if ($eligible) {
        expect(DB::table('sun_transactions')->value('signed_suns'))->toBe(2)
            ->and(DB::table('sun_transactions')->value('business_date'))->toBe($date)
            ->and(DB::table('referral_bonus_days')->value('effective_date'))->toBe($date);
    }
})->with([['2026-09-30', false], ['2026-10-01', true], ['2026-10-02', true]]);

it('replays establishment and rejects conflicting reuse or a second root', function () {
    $b = s4Insert('customers', ['display_name' => 'Other guest']);
    $command = new RelationshipEvidence($b, $this->a, 'source', 'explicit evidence', CarbonImmutable::parse('2026-09-01'));
    $op = ($this->op)();
    $s = app(ReferralService::class);
    $root = $s->establish($op, $command);
    expect($s->establish($op, $command)->id)->toBe($root->id);
    expect(fn () => $s->establish($op, new RelationshipEvidence($b, $this->a, 'other', 'changed', CarbonImmutable::parse('2026-09-01'))))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $s->establish(($this->op)(), $command))->toThrow(ApplicationError::class, 'existing_referral_requires_continuity');
    expect(DB::table('referral_relationships')->where('referred_customer_id', $b)->count())->toBe(1);
});

it('accepts trusted explicit Guest provenance without fabricating an Operator', function () {
    $b = s4Insert('customers', ['display_name' => 'Guest own entry']);
    $op = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::System), 'referral-v1', new JsonObject((object) ['trusted_guest_receipt' => 'session-source']), $this->clock);
    $root = app(ReferralService::class)->establish($op, new RelationshipEvidence($b, $this->a, 'guest-session:verified', 'Explicit verified Guest source', CarbonImmutable::parse('2026-10-04')));
    expect(DB::table('referral_relationship_history')->where('relationship_id', $root->id)->value('confirmed_by'))->toBeNull();
});

it('appends an audited correction without changing the root or old history and safely replays', function () {
    $new = s4Insert('customers', ['display_name' => 'Corrected A']);
    $old = DB::table('referral_relationship_history')->where('id', $this->historyId)->first();
    $op = ($this->op)();
    $command = new RelationshipEvidence($this->b, $new, 'correction:verified', 'Verified correction', CarbonImmutable::parse('2026-09-02'), 'admin_confirmation');
    $s = app(ReferralService::class);
    $history = $s->appendCorrection($op, $this->root->id, $this->historyId, $command);
    expect($history->version)->toBe(2)->and($history->old_referrer_customer_id)->toBe($this->a)
        ->and($s->appendCorrection($op, $this->root->id, $this->historyId, $command)->id)->toBe($history->id)
        ->and(DB::table('referral_relationship_history')->where('id', $this->historyId)->first())->toEqual($old)
        ->and(DB::table('referral_relationships')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'referral.corrected')->count())->toBe(1);
});

it('validates continuity and refuses mismatched or competing roots without mutation', function () {
    $validate = function (?string $expected) {
        return (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($expected) {
            (new PostgresLocks)->customers($scope, [$this->b]);

            return app(ReferralService::class)->validateContinuityInTransaction($scope, $this->b, $expected);
        });
    };
    expect($validate($this->root->id)->id)->toBe($this->root->id);
    expect(fn () => $validate(null))->toThrow(ApplicationError::class, 'referral_continuity_requires_review');
    s4Insert('referral_relationships', ['referred_customer_id' => $this->b]);
    expect(fn () => $validate($this->root->id))->toThrow(ApplicationError::class);
    expect(DB::table('sun_transactions')->count())->toBe(0);
});

it('records first chronology independently but rejects confirmation time substituted for the travel date', function () {
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($f) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$f['booking']], [$this->b]);
        app(ReferralService::class)->recordFirstEvidenceInTransaction($scope, new FirstEvidence($this->b, 'FirstConfirmed', 'register', 'Verified first', BusinessDate::parse('2026-10-03'), $f['participant']), new OperationIds, $locks);
    }))->toThrow(ApplicationError::class, 'factual_completion_date_conflict');
    expect(DB::table('customers')->where('id', $this->b)->value('first_qualifying_state'))->toBeNull();
});

it('preserves a final disabled outcome and independent first evidence after enabling', function () {
    config(['referrals.enabled' => false]);
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $op = ($this->op)();
    $event = ($this->settle)($f, $op);
    config(['referrals.enabled' => true]);
    expect(($this->settle)($f, $op)->id)->toBe($event->id)
        ->and(($this->settle)($f, ($this->op)(), false)->id)->toBe($event->id)
        ->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('referral_bonus_days')->count())->toBe(0)
        ->and(DB::table('customers')->where('id', $this->b)->value('first_qualifying_state'))->toBe('FirstConfirmed');
});

it('refuses absent activation evidence and rolls first evidence back atomically', function () {
    config(['referrals.approval_reference' => null]);
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $audit = DB::table('audit_logs')->count();
    expect(fn () => ($this->settle)($f))->toThrow(ApplicationError::class, 'referral_activation_requires_review');
    expect(DB::table('referral_reward_events')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe($audit)
        ->and(DB::table('customers')->where('id', $this->b)->value('first_qualifying_state'))->toBeNull();
});

it('holds unknown first evidence for review without guessing rewards', function () {
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $event = ($this->settle)($f, null, false);
    expect($event->processing_status->value)->toBe('NeedsReview')->and($event->is_first_qualifying_completion)->toBeNull()
        ->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('referral_bonus_days')->count())->toBe(0);
});

it('freezes Normal reward before the first bonus upgrades an eleven-day referrer', function () {
    foreach (range(1, 11) as $day) {
        s4Insert('travel_day_facts', ['customer_id' => $this->a, 'travel_date' => sprintf('2026-09-%02d', $day), 'source_type' => 'historical_import',
            'imported_at' => '2026-09-20', 'evidence_note' => 'Verified register', 'source_reference' => 'register', 'source_key' => 'A:'.$day, 'verified_by' => $this->operator, 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
    }
    $f = s4Travel($this->b, $this->operator, '2026-10-02');
    s4Insert('travel_day_facts', ['customer_id' => $this->b, 'participant_id' => $f['participant'], 'travel_date' => '2026-10-01', 'source_type' => 'system_trip',
        'source_reference' => 'attendance', 'source_key' => $f['participant'].':middle', 'verified_by' => $this->operator, 'verified_at' => '2026-10-03', 'validity_status' => 'Valid']);
    $op = ($this->op)();
    $event = ($this->settle)($f, $op);
    expect($event->membership_level_snapshot->value)->toBe('Normal')->and($event->calculated_suns)->toBe(3)
        ->and(DB::table('membership_history')->where('customer_id', $this->a)->value('new_level'))->toBe('VIP');
    $before = DB::table('sun_transactions')->count();
    expect(($this->settle)($f, $op)->calculated_suns)->toBe(3)->and(DB::table('sun_transactions')->count())->toBe($before);
});

it('keeps Guest and Inactive referrers ineligible without losing first facts', function (bool $guest) {
    DB::table('customers')->where('id', $this->a)->update($guest ? ['registered_at' => null, 'member_status' => null, 'registration_source' => null] : ['member_status' => 'Inactive']);
    $event = ($this->settle)(s4Travel($this->b, $this->operator, '2026-10-01'));
    expect($event->eligibility_outcome->value)->toBe('Ineligible')->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('customers')->where('id', $this->b)->value('first_qualifying_state'))->toBe('FirstConfirmed');
})->with([true, false]);

it('rolls back ledger bonus membership and audit when outbox creation fails', function () {
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $before = DB::table('audit_logs')->count();
    // Owner-only test fixture injects an outbox failure; service writes still use the runtime role.
    DB::connection('pgsql')->statement("CREATE FUNCTION public.s4_fail_notification() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''S4 injected outbox failure''; END'");
    DB::connection('pgsql')->statement('CREATE TRIGGER s4_fail BEFORE INSERT ON public.notifications FOR EACH ROW EXECUTE FUNCTION public.s4_fail_notification()');
    try {
        expect(fn () => ($this->settle)($f))->toThrow(QueryException::class, 'S4 injected outbox failure');
        expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('referral_bonus_days')->count())->toBe(0)
            ->and(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe($before)
            ->and(DB::table('customers')->where('id', $this->b)->value('first_qualifying_state'))->toBeNull();
    } finally {
        DB::connection('pgsql')->statement('DROP TRIGGER s4_fail ON public.notifications');
        DB::connection('pgsql')->statement('DROP FUNCTION public.s4_fail_notification()');
    }
});

it('rejects non-Admin corrections and mismatched Booking ownership', function () {
    $operator = s4Insert('operators', ['display_name' => 'Guide', 'role_reference' => 'Guide']);
    $this->actor = new ActorContext(AuditActorKind::Operator, $operator);
    expect(fn () => app(ReferralService::class)->appendCorrection(($this->op)(), $this->root->id, $this->historyId, ($this->command)()))->toThrow(ApplicationError::class, 'forbidden');
    $this->actor = new ActorContext(AuditActorKind::Operator, $this->operator);
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $other = s4Insert('customers', ['display_name' => 'Not traveler']);
    $command = new RelationshipEvidence($other, $this->a, 'wrong-booking', 'Explicit source does not prove ownership', CarbonImmutable::parse('2026-09-01'), bookingId: $f['booking']);
    expect(fn () => app(ReferralService::class)->establish(($this->op)(), $command))->toThrow(ApplicationError::class, 'referral_booking_ownership_conflict');
});

it('refuses a late referrer attribution instead of awarding earlier travel', function () {
    $new = s4Insert('customers', ['display_name' => 'New member', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $history = app(ReferralService::class)->appendCorrection(($this->op)(), $this->root->id, $this->historyId,
        new RelationshipEvidence($this->b, $new, 'late-correction', 'Late relationship', CarbonImmutable::parse('2026-10-03'), 'admin_confirmation'));
    $this->a = $new;
    $this->historyId = $history->id;
    expect(fn () => ($this->settle)(s4Travel($this->b, $this->operator, '2026-10-01')))->toThrow(ApplicationError::class, 'late_referral_attribution_requires_review');
    expect(DB::table('sun_transactions')->count())->toBe(0);
});

it('preserves settled sources across corrections and refuses reattribution of the same trip', function () {
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $event = ($this->settle)($f);
    $original = DB::table('sun_transactions')->first();
    $new = s4Insert('customers', ['display_name' => 'New A']);
    $history = app(ReferralService::class)->appendCorrection(($this->op)(), $this->root->id, $this->historyId,
        new RelationshipEvidence($this->b, $new, 'correct', 'Review impacts without financial rewrite', CarbonImmutable::parse('2026-10-04'), 'admin_confirmation'));
    $this->a = $new;
    $this->historyId = $history->id;
    expect(fn () => ($this->settle)($f, null, false))->toThrow(ApplicationError::class, 'referral_source_conflict');
    expect(DB::table('sun_transactions')->first())->toEqual($original)
        ->and(DB::table('referral_reward_events')->where('id', $event->id)->value('referrer_customer_id_snapshot'))->toBe($original->customer_id);
    $receipt = json_decode(DB::table('audit_logs')->where('action', 'referral.corrected')->value('after_values'));
    expect($receipt->result->review_impacts->requires_review)->toBeTrue();
});

it('records verified date-only earlier history with audited impacts and no award backfill', function () {
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    ($this->settle)($f);
    $ledger = DB::table('sun_transactions')->first();
    $op = ($this->op)();
    $command = new FirstEvidence($this->b, 'FirstConfirmed', 'original-register:earlier', 'Verified earlier complete trip, date precision only', BusinessDate::parse('2026-08-01'));
    $record = function ($command, $operation) {
        return (new Transactions($this->db))->run($operation, function ($scope) use ($command) {
            (new PostgresLocks)->customers($scope, [$this->b]);

            return app(ReferralService::class)->recordFirstEvidenceInTransaction($scope, $command, new OperationIds);
        });
    };
    expect($record($command, $op)->date)->toBe('2026-08-01')->and($record($command, $op)->date)->toBe('2026-08-01');
    expect(DB::table('customers')->where('id', $this->b)->value('first_qualifying_completed_at'))->toBeNull()
        ->and(DB::table('sun_transactions')->first())->toEqual($ledger);
    expect(fn () => $record(new FirstEvidence($this->b, 'FirstConfirmed', 'different', 'Conflicting key', BusinessDate::parse('2026-07-01')), $op))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('distinguishes confirmed absence and unknown history from first completion', function () {
    foreach (['Unknown', 'NoneConfirmed'] as $state) {
        (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($state) {
            (new PostgresLocks)->customers($scope, [$this->b]);
            app(ReferralService::class)->recordFirstEvidenceInTransaction($scope, new FirstEvidence($this->b, $state, 'register:'.$state, 'Admin verified history state'), new OperationIds);
        });
        expect(DB::table('customers')->where('id', $this->b)->value('first_qualifying_state'))->toBe($state)
            ->and(DB::table('customers')->where('id', $this->b)->value('first_qualifying_completed_on'))->toBeNull();
    }
    expect(DB::table('referral_reward_events')->count())->toBe(0);
});

it('records a later trip reward without another first bonus', function () {
    ($this->settle)(s4Travel($this->b, $this->operator, '2026-09-30'));
    $event = ($this->settle)(s4Travel($this->b, $this->operator, '2026-10-02'), null, false);
    expect($event->is_first_qualifying_completion)->toBeFalse()->and($event->bonus_day_outcome->value)->toBe('NotFirst')
        ->and(DB::table('sun_transactions')->count())->toBe(1)->and(DB::table('referral_bonus_days')->count())->toBe(0);
});

it('retains a preauthorized manual VIP snapshot on the decision business date', function () {
    app(ManualVipGrantService::class)->grant(($this->op)(), $this->a, BusinessDate::parse('2026-10-04'), 'Verified grant', 'Verified historical Customer evidence');
    $this->clock->at = $this->clock->at->addDay();
    $event = ($this->settle)(s4Travel($this->b, $this->operator, '2026-10-01'));
    expect($event->membership_level_snapshot->value)->toBe('VIP')->and($event->reward_rate)->toBe(2)
        ->and($event->calculated_suns)->toBe(4)->and($event->manual_grant_id_snapshot)->not->toBeNull();
});

it('does not authorize spending through the real referral verifier', function () {
    (new Transactions($this->db))->run(($this->op)(), function ($scope) {
        expect(fn () => app(SunAuthority::class)->verify($scope, 'redemption', 'verified-deployment-approval', new JsonObject((object) [])))
            ->toThrow(ApplicationError::class, 'policy_pending');
        expect(fn () => app(SunAuthority::class)->verify($scope, 'referral.post', 'wrong-approval', new JsonObject((object) ['event_id' => (string) Str::uuid()])))
            ->toThrow(ApplicationError::class, 'referral_authority_requires_review');
    });
});

it('serializes another referral mutation on the same B before root writes', function () {
    config(['database.connections.s4_contender' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s4_contender');
    try {
        (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($other) {
            (new PostgresLocks)->customers($scope, [$this->b]);
            $other->beginTransaction();
            $other->statement("SET LOCAL lock_timeout = '100ms'");
            try {
                expect(fn () => $other->table('customers')->where('id', $this->b)->lockForUpdate()->first())
                    ->toThrow(QueryException::class, 'lock timeout');
            } finally {
                $other->rollBack();
            }
        });
        expect($other->table('customers')->where('id', $this->b)->lockForUpdate()->first()->id)->toBe($this->b);
    } finally {
        DB::purge('s4_contender');
    }
});

it('resolves unknown first evidence without resampling a saved Normal reward rate', function () {
    $f = s4Travel($this->b, $this->operator, '2026-10-01');
    $pending = ($this->settle)($f, null, false);
    $snapshot = $pending->eligibility_snapshot_at->toIso8601String();
    // Later current qualification is deliberately different; resolution must use saved evidence.
    foreach (range(1, 12) as $day) {
        s4Insert('travel_day_facts', ['customer_id' => $this->a, 'travel_date' => sprintf('2026-09-%02d', $day), 'source_type' => 'historical_import',
            'source_reference' => 'later verified register', 'source_key' => 'later:'.$day, 'evidence_note' => 'Verified import', 'imported_at' => '2026-10-04',
            'verified_by' => $this->operator, 'verified_at' => '2026-10-04', 'validity_status' => 'Valid']);
    }
    $resolved = ($this->settle)($f);
    expect($resolved->id)->toBe($pending->id)->and($resolved->processing_status->value)->toBe('Succeeded')
        ->and($resolved->membership_level_snapshot->value)->toBe('Normal')->and($resolved->reward_rate)->toBe(1)
        ->and($resolved->eligibility_snapshot_at->toIso8601String())->toBe($snapshot)
        ->and(DB::table('sun_transactions')->count())->toBe(1);
});

it('keeps distinct post-bonus evaluation receipts for two events sharing one outer operation', function () {
    $b2 = s4Insert('customers', ['display_name' => 'Second Guest']);
    $root2 = app(ReferralService::class)->establish(($this->op)(), new RelationshipEvidence($b2, $this->a, 'entry:second', 'Explicit second Guest source', CarbonImmutable::parse('2026-09-01')));
    $history2 = DB::table('referral_relationship_history')->where('relationship_id', $root2->id)->value('id');
    $f1 = s4Travel($this->b, $this->operator, '2026-10-01');
    $f2 = s4Travel($b2, $this->operator, '2026-10-02');
    $ids = new OperationIds;
    (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($b2, $root2, $history2, $f1, $f2, $ids) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$f1['booking'], $f2['booking']], [$this->a, $this->b, $b2], [$this->root->id, $root2->id]);
        $s = app(ReferralService::class);
        foreach ([[$this->b, $this->historyId, $f1, '2026-10-01'], [$b2, $history2, $f2, '2026-10-02']] as [$b, $h, $f, $date]) {
            $s->recordFirstEvidenceInTransaction($scope, new FirstEvidence($b, 'FirstConfirmed', 'register:'.$b, 'Prior history verified', BusinessDate::parse($date), $f['participant']), $ids, $locks);
            $s->settleInTransaction($scope, $locks, $h, $f['participant'], $ids);
        }
    });
    expect(DB::table('sun_transactions')->count())->toBe(2)->and(DB::table('referral_bonus_days')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('entity_id', $this->a)->where('action', 'like', 'membership.evaluated:%')->count())->toBe(2);
});
