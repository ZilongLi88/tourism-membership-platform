<?php

use App\Enums\AuditActorKind;
use App\Models\SunTransaction;
use App\Services\LittleSunService;
use App\Services\MembershipService;
use App\Services\NotificationService;
use App\Services\SettingsService;
use App\Support\Financial\FinancialContext;
use App\Support\Referrals\ReferralSunAuthority;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use App\Support\Suns\Redemption;
use App\Support\Suns\ReturnDecision;
use App\Support\Suns\SunAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('services', 's3');

/** Explicit test-only approvals; no production permission or activation policy is supplied. */
final class S3SourceAuthority implements SunAuthority
{
    public array $approved = [];

    public function verify(TransactionScope $scope, string $capability, ?string $evidenceReference, JsonObject $subject): void
    {
        $scope->assertActive();
        $key = $capability.':'.$evidenceReference;
        $expected = $this->approved[$key] ?? null;
        if ($expected === null || $expected['actor'] !== $scope->operation->actor->operatorId) {
            throw new ApplicationError('policy_pending');
        }
        $expected['subject']->assertSame($subject);
    }
}

function s3Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s3Booking(string $operator, ?string $customer = null): array
{
    $customer ??= s3Insert('customers', ['display_name' => 'Verified member', 'created_at' => '2026-01-01', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified fixture']);
    $tour = s3Insert('tours', ['title' => 'Fixture']);
    $departure = s3Insert('departures', ['tour_id' => $tour, 'starts_at' => '2026-09-26T22:00Z', 'ends_at' => '2026-09-27T06:00Z', 'start_date' => '2026-09-27', 'end_date' => '2026-09-27', 'status' => 'Published']);
    $booking = s3Insert('bookings', ['departure_id' => $departure, 'booker_customer_id' => $customer, 'status' => 'Pending']);
    $participant = s3Insert('booking_participants', ['booking_id' => $booking, 'customer_id' => $customer, 'participant_identity_snapshot' => 'Verified traveler',
        'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-13', 'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '20.00', 'cash_amount' => '120.00',
        'suns_used_total' => 0, 'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-13', 'currency' => 'NZD']);

    return compact('customer', 'tour', 'departure', 'booking', 'participant');
}

function s3Travel(array $f, string $operator, array $changes = []): void
{
    DB::table('booking_participants')->where('id', $f['participant'])->update(array_replace([
        'travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-29', 'completion_confirmed_by' => $operator,
        'completion_source_key' => 'completion:'.$f['participant'], 'registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active',
        'membership_level_snapshot' => 'Normal', 'membership_snapshot_at' => '2026-09-26T22:00Z', 'snapshot_qualification_source' => 'rolling',
        'own_reward_rate' => 2, 'own_reward_rule_version' => 'frozen-v1', 'own_qualifying_travel_days' => 2, 'own_calculated_suns' => 4, 'own_eligibility_outcome' => 'Eligible',
    ], $changes));
    foreach (['2026-09-26', '2026-09-27'] as $date) {
        s3Insert('travel_day_facts', ['customer_id' => $f['customer'], 'participant_id' => $f['participant'], 'travel_date' => $date, 'source_type' => 'system_trip',
            'source_reference' => 'verified-attendance', 'source_key' => $f['participant'].':'.$date, 'verified_by' => $operator, 'verified_at' => '2026-09-29', 'validity_status' => 'Valid']);
    }
}

// Test-only daily completion preparation; production orchestration remains outside S7 amendment.
function s3DailyTravel(array $f, string $operator): void
{
    s3Travel($f, $operator, ['own_reward_rate' => null, 'own_reward_rule_version' => 'own-daily-v1']);
}

function s3DailyPost(TransactionScope $scope, $locks, array $f, string $completion, OperationIds $ids): SunTransaction
{
    $last = null;
    foreach ($scope->connection->table('travel_day_facts')->where('participant_id', $f['participant'])->orderBy('travel_date')->get() as $fact) {
        $history = app(MembershipService::class)->recordDailyInTransaction($scope, $locks, $fact->id, $ids);
        $last = app(LittleSunService::class)->postOwnDayInTransaction($scope, $locks, $fact->id, $history->id, $completion, $ids);
    }
    $scope->connection->table('booking_participants')->where('id', $f['participant'])->update(['own_settled_at' => '2026-09-30']);

    return $last;
}

function s3Credit(array $f, string $operator, int $quantity = 100): void
{
    // Pre-existing, fully audited ledger fixture; S3 has no adjustment entry point.
    DB::transaction(function () use ($f, $operator, $quantity) {
        $operation = (string) Str::uuid();
        $id = s3Insert('sun_transactions', ['customer_id' => $f['customer'], 'transaction_type' => 'manual_adjustment', 'signed_suns' => $quantity,
            'operation_key' => $operation, 'source_key' => 'fixture:'.$operation, 'business_date' => '2026-09-01', 'performed_by' => $operator, 'reason' => 'Existing audited fixture']);
        s3Insert('audit_logs', ['entity_type' => 'SunTransaction', 'entity_id' => $id, 'action' => 'fixture', 'actor_kind' => 'Operator', 'performed_by' => $operator,
            'performed_at' => '2026-09-01', 'reason' => 'Existing audited fixture', 'operation_key' => $operation,
            'after_values' => json_encode(['customer_id' => $f['customer'], 'signed_suns' => $quantity, 'correction_of_transaction_id' => null])]);
    });
}

function s3Cancel(array $f, string $operator, string $operation): string
{
    DB::table('booking_participants')->where('id', $f['participant'])->update(['travel_status' => 'Cancelled']);

    return s3Insert('audit_logs', ['entity_type' => 'BookingParticipant', 'entity_id' => $f['participant'], 'action' => 'cancel', 'actor_kind' => 'Operator', 'performed_by' => $operator,
        'performed_at' => '2026-09-14', 'reason' => 'Verified ordinary cancellation', 'operation_key' => $operation, 'after_values' => json_encode(['travel_status' => 'Cancelled'])]);
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S3 requires the isolated PostgreSQL database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    $this->db = DB::connection();
    $this->operator = s3Insert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->actor = new ActorContext(AuditActorKind::Operator, $this->operator);
    $this->clock = new class implements Clock
    {
        public CarbonImmutable $at;

        public function __construct()
        {
            $this->at = CarbonImmutable::parse('2026-09-30T00:00Z');
        }

        public function now(): CarbonImmutable
        {
            return $this->at;
        }
    };
    $this->op = fn (?string $key = null, ?JsonObject $command = null) => new OperationContext($key ?? (string) Str::uuid(), $this->actor, 'frozen-v1', $command ?? new JsonObject((object) []), $this->clock);
    $this->authority = new S3SourceAuthority;
    app()->instance(SunAuthority::class, $this->authority);
    $this->service = app(LittleSunService::class);
    $this->f = s3Booking($this->operator);
    $this->approve = function (string $capability, string $reference, JsonObject $subject) {
        $this->authority->approved[$capability.':'.$reference] = ['actor' => $this->operator, 'subject' => $subject];
    };
    $this->redemption = function (int $quantity = 3, ?string $source = null, ?array $f = null) {
        $f ??= $this->f;
        $command = new Redemption($f['booking'], $f['customer'], $source ?? (string) Str::uuid(), [$f['participant'] => $quantity], (string) Str::uuid());
        ($this->approve)('redemption', $command->authorityReference, $command->json());

        return $command;
    };
    $this->redeem = function (Redemption $command, ?OperationContext $op = null) {
        $ids = new OperationIds;

        return (new Transactions($this->db))->run($op ?? ($this->op)(), function ($scope) use ($command, $ids) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$command->bookingId], [$command->ownerId]);

            return $this->service->redeemInTransaction($scope, $locks, $command, $ids);
        });
    };
    $this->own = function (?OperationContext $op = null, ?string $completion = null) {
        $ids = new OperationIds;

        return (new Transactions($this->db))->run($op ?? ($this->op)(), function ($scope) use ($ids, $completion) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$this->f['customer']]);

            return s3DailyPost($scope, $locks, $this->f, $completion ?? 'completion:'.$this->f['participant'], $ids);
        });
    };
    s3Insert('system_settings', ['setting_key' => 'sun_nzd_value', 'version' => 1, 'value_type' => 'decimal', 'value' => '0.335000',
        'effective_from' => '2026-09-01', 'changed_at' => '2026-09-01', 'changed_by' => $this->operator, 'reason' => 'Existing setting fixture']);
});

afterEach(function () {
    DB::purge('s3_competitor');
});

it('reads exact persisted balances including negative history without mutation or anonymous access', function () {
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('0');
    s3Credit($this->f, $this->operator, 2147483647);
    s3Credit($this->f, $this->operator, 2147483647);
    $before = DB::table('audit_logs')->count();
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('4294967294');
    expect(DB::table('audit_logs')->count())->toBe($before);
    expect(fn () => $this->service->balance(new ActorContext(AuditActorKind::System), $this->f['customer']))->toThrow(ApplicationError::class, 'forbidden');
    expect(DB::table('notifications')->count())->toBe(0);
    s3Credit($this->f, $this->operator, -2147483648);
    s3Credit($this->f, $this->operator, -2147483648);
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('-2');
});

it('posts daily Own from saved actual dates and rate with source replay and atomic provenance', function () {
    s3DailyTravel($this->f, $this->operator);
    $op = ($this->op)();
    $first = ($this->own)($op);
    expect($first->signed_suns)->toBe(2)->and($first->business_date->format('Y-m-d'))->toBe('2026-09-27');
    expect($first->reward_rate)->toBe(2)->and($first->customer_id)->toBe($this->f['customer']);
    expect(($this->own)($op)->id)->toBe($first->id);
    expect(($this->own)()->id)->toBe($first->id);
    expect(fn () => ($this->own)($op, 'different-completion'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('sun_transactions')->count())->toBe(2)->and(DB::table('notifications')->count())->toBe(2);
    expect(DB::table('audit_logs')->where('entity_id', $first->id)->exists())->toBeTrue();
    expect(DB::table('membership_history')->count())->toBe(2)->and(DB::table('jobs')->count())->toBe(0);
});

it('refuses invalid Own decisions rather than inferring or repairing them', function (array $changes, string $reason) {
    s3Travel($this->f, $this->operator, $changes);
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$this->f['customer']]);

        return $this->service->postOwnInTransaction($scope, $locks, $this->f['participant'], 'completion:'.$this->f['participant'], new OperationIds);
    }))->toThrow(ApplicationError::class, 'daily_own_source_required');
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
})->with([
    [['own_reward_rate' => 3, 'own_calculated_suns' => 6], 'invalid_reward_snapshot'],
    [['own_qualifying_travel_days' => 3, 'own_calculated_suns' => 6], 'invalid_reward_snapshot'],
    [['own_eligibility_outcome' => 'PendingDecision', 'own_calculated_suns' => null, 'own_reward_rate' => null], 'invalid_membership_evidence'],
]);

it('rejects source-only evidence with no travel facts', function () {
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$this->f['customer']]);

        return $this->service->postOwnInTransaction($scope, $locks, $this->f['participant'], 'completion:'.$this->f['participant'], new OperationIds);
    }))->toThrow(ApplicationError::class, 'daily_own_source_required');
    expect(DB::table('sun_transactions')->count())->toBe(0);
});

it('redeems explicit quantities with exact allocations and keeps historical prices unchanged on replay', function () {
    s3Credit($this->f, $this->operator);
    $command = ($this->redemption)();
    $op = ($this->op)();
    $first = ($this->redeem)($command, $op);
    expect($first->signed_suns)->toBe(-3)->and($first->sun_value_snapshot)->toBe('0.335000')->and($first->nzd_amount_snapshot)->toBe('1.01');
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('97');
    expect(DB::table('booking_participants')->value('cash_amount'))->toBe('120.00');
    expect(DB::table('booking_participants')->value('sun_discount_amount_total'))->toBe('1.01');
    s3Insert('system_settings', ['setting_key' => 'sun_nzd_value', 'version' => 2, 'value_type' => 'decimal', 'value' => '0.500000', 'effective_from' => '2026-09-29', 'changed_at' => '2026-09-29', 'changed_by' => $this->operator, 'reason' => 'New fixture value']);
    expect(($this->redeem)($command, $op)->id)->toBe($first->id);
    expect(($this->redeem)($command)->sun_value_snapshot)->toBe('0.335000');
    expect(DB::table('sun_redemption_allocations')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
    expect(($this->redeem)(($this->redemption)())->sun_value_snapshot)->toBe('0.500000');
});

it('refuses absent or mismatched spending authority even with an Admin actor and balance', function () {
    s3Credit($this->f, $this->operator);
    $command = new Redemption($this->f['booking'], $this->f['customer'], 'explicit-request', [$this->f['participant'] => 3], null);
    expect(fn () => ($this->redeem)($command))->toThrow(ApplicationError::class, 'policy_pending');
    $approved = ($this->redemption)();
    $different = new Redemption($approved->bookingId, $approved->ownerId, $approved->sourceIdentity, [$this->f['participant'] => 4], $approved->authorityReference);
    expect(fn () => ($this->redeem)($different))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('sun_redemption_allocations')->count())->toBe(0);
});

it('rejects insufficient balance tour-fee overrun and cross-Booking allocation', function () {
    expect(fn () => ($this->redeem)(($this->redemption)()))->toThrow(ApplicationError::class, 'insufficient_suns');
    s3Credit($this->f, $this->operator, 1000);
    expect(fn () => ($this->redeem)(($this->redemption)(300)))->toThrow(ApplicationError::class, 'tour_fee_exceeded');
    $other = s3Booking($this->operator);
    $command = new Redemption($this->f['booking'], $this->f['customer'], 'cross-booking', [$other['participant'] => 1], 'verified-input');
    ($this->approve)('redemption', 'verified-input', $command->json());
    expect(fn () => ($this->redeem)($command))->toThrow(ApplicationError::class, 'allocation_ownership_conflict');
    expect(DB::table('sun_redemption_allocations')->count())->toBe(0);
});

it('rejects conflicting scoped operation reuse and reused redemption identity', function () {
    s3Credit($this->f, $this->operator);
    $op = ($this->op)();
    $first = ($this->redemption)();
    ($this->redeem)($first, $op);
    $different = ($this->redemption)(4, $first->sourceIdentity);
    expect(fn () => ($this->redeem)($different, $op))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => ($this->redeem)($different))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('sun_redemption_allocations')->count())->toBe(1);
});

it('returns explicit original Suns independently of cash and preserves paired replay', function () {
    $this->clock->at = CarbonImmutable::parse('2026-09-15');
    s3Credit($this->f, $this->operator);
    $debit = ($this->redeem)(($this->redemption)());
    $allocation = DB::table('sun_redemption_allocations')->value('id');
    $op = ($this->op)();
    $audit = s3Cancel($this->f, $this->operator, $op->operationKey);
    $command = new ReturnDecision($allocation, 2, $audit, 'Explicit independent Sun return');
    $first = $this->service->returnSuns($op, $command);
    expect($first->signed_suns)->toBe(2)->and($first->original_redemption_id)->toBe($debit->id)->and($first->sun_value_snapshot)->toBe('0.335000')->and($first->nzd_amount_snapshot)->toBeNull();
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('99');
    expect($this->service->returnSuns($op, $command)->id)->toBe($first->id);
    expect(fn () => $this->service->returnSuns($op, new ReturnDecision($allocation, 1, $audit, 'Changed decision')))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('sun_returns')->count())->toBe(1)->and(DB::table('sun_returns')->value('status'))->toBe('Succeeded');
    expect(DB::table('refunds')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0);
    $next = ($this->op)();
    $nextAudit = s3Cancel($this->f, $this->operator, $next->operationKey);
    expect(fn () => $this->service->returnSuns($next, new ReturnDecision($allocation, 2, $nextAudit, 'Too much')))->toThrow(ApplicationError::class, 'sun_return_exceeds_allocation');
    expect(DB::table('notifications')->count())->toBe(2);
});

it('refuses invalid cancellation operation and retains unfinished return reservations', function () {
    $this->clock->at = CarbonImmutable::parse('2026-09-15');
    s3Credit($this->f, $this->operator);
    ($this->redeem)(($this->redemption)());
    $allocation = DB::table('sun_redemption_allocations')->value('id');
    $op = ($this->op)();
    $audit = s3Cancel($this->f, $this->operator, $op->operationKey);
    expect(fn () => $this->service->returnSuns(($this->op)(), new ReturnDecision($allocation, 1, $audit, 'Wrong operation')))->toThrow(ApplicationError::class, 'invalid_cancellation_evidence');
    s3Insert('sun_returns', ['original_allocation_id' => $allocation, 'cancellation_audit_id' => $audit, 'operation_key' => $op->operationKey, 'return_suns' => 3,
        'confirmed_by' => $this->operator, 'confirmed_at' => '2026-09-15', 'reason' => 'Existing approved unfinished return', 'status' => 'Failed', 'failure_information' => 'Held for review']);
    $next = ($this->op)();
    $other = s3Cancel($this->f, $this->operator, $next->operationKey);
    expect(fn () => $this->service->returnSuns($next, new ReturnDecision($allocation, 1, $other, 'No release')))->toThrow(ApplicationError::class, 'sun_return_exceeds_allocation');
});

it('rolls ledger audit and outbox back together on notification failure', function (string $path) {
    $this->clock->at = CarbonImmutable::parse('2026-09-15');
    s3Credit($this->f, $this->operator);
    if ($path === 'return') {
        ($this->redeem)(($this->redemption)());
        $op = ($this->op)();
        $audit = s3Cancel($this->f, $this->operator, $op->operationKey);
        $decision = new ReturnDecision(DB::table('sun_redemption_allocations')->value('id'), 1, $audit, 'Approved');
    } elseif ($path === 'own') {
        $this->clock->at = CarbonImmutable::parse('2026-09-30');
        s3DailyTravel($this->f, $this->operator);
    }
    $before = array_map(fn ($t) => DB::table($t)->count(), ['sun_transactions', 'sun_returns', 'sun_redemption_allocations', 'audit_logs', 'notifications']);
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            throw new RuntimeException('outbox failure');
        }
    });
    expect(fn () => match ($path) {
        'return' => $this->service->returnSuns($op, $decision), 'own' => ($this->own)(), default => ($this->redeem)(($this->redemption)())
    })->toThrow(RuntimeException::class, 'outbox failure');
    expect(array_map(fn ($t) => DB::table($t)->count(), ['sun_transactions', 'sun_returns', 'sun_redemption_allocations', 'audit_logs', 'notifications']))->toBe($before);
})->with(['own', 'redemption', 'return']);

function s3Referral(array $f, string $operator, bool $first = false): array
{
    s3Travel($f, $operator);
    $referrer = s3Insert('customers', ['display_name' => 'Referrer', 'registered_at' => '2026-01-01', 'registration_source' => 'Verified fixture', 'member_status' => 'Active']);
    $root = s3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    $history = s3Insert('referral_relationship_history', ['relationship_id' => $root, 'version' => 1, 'new_referrer_customer_id' => $referrer,
        'relationship_status' => 'Confirmed', 'source_type' => 'explicit_entry', 'source_note' => 'Explicit relationship evidence', 'submitted_at' => '2026-09-01',
        'submitted_by_customer_id' => $f['customer'], 'confirmed_at' => '2026-09-02', 'effective_from' => '2026-09-01', 'changed_at' => '2026-09-02', 'reason' => 'Original evidence']);
    if ($first) {
        DB::transaction(function () use ($f, $operator) {
            $before = DB::selectOne('SELECT to_jsonb(t)::text AS data FROM customers t WHERE id=?', [$f['customer']])->data;
            DB::table('customers')->where('id', $f['customer'])->update(['first_qualifying_state' => 'FirstConfirmed', 'first_qualifying_participant_id' => $f['participant'],
                'first_qualifying_completed_on' => '2026-09-27', 'first_qualifying_verified_by' => $operator, 'first_qualifying_verified_at' => '2026-09-29']);
            $after = DB::selectOne('SELECT to_jsonb(t)::text AS data FROM customers t WHERE id=?', [$f['customer']])->data;
            s3Insert('audit_logs', ['entity_type' => 'Customer', 'entity_id' => $f['customer'], 'action' => 'fixture-evidence', 'before_values' => $before, 'after_values' => $after,
                'actor_kind' => 'Operator', 'performed_by' => $operator, 'performed_at' => '2026-09-29', 'reason' => 'Verified first evidence fixture', 'operation_key' => (string) Str::uuid()]);
        });
    }
    $event = s3Insert('referral_reward_events', ['relationship_history_id' => $history, 'participant_id' => $f['participant'], 'referrer_customer_id_snapshot' => $referrer,
        'referred_customer_id_snapshot' => $f['customer'], 'first_qualifying_state_snapshot' => 'FirstConfirmed', 'is_first_qualifying_completion' => $first, 'first_completion_source_snapshot' => $first ? 'completion:'.$f['participant'] : null,
        'source_key' => 'referral:'.$f['participant'], 'event_business_date' => '2026-09-27', 'eligibility_snapshot_at' => '2026-09-29',
        'registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'Normal', 'pre_event_qualifying_days' => 11,
        'qualification_source_snapshot' => 'rolling', 'qualifying_travel_days' => 2, 'reward_rate' => 1, 'calculated_suns' => 2, 'eligibility_outcome' => 'Eligible',
        'bonus_day_outcome' => $first ? 'Awarded' : 'NotFirst', 'outcome_reason' => 'Saved approved non-first decision', 'reward_rule_version' => 'frozen-v1', 'processing_status' => 'Pending']);

    return compact('referrer', 'root', 'history', 'event');
}

it('posts only explicitly enabled referral evidence with original beneficiary dates and replay', function () {
    $f = s3Referral($this->f, $this->operator);
    $reference = 'verified-activation-and-event-evidence';
    $intent = new JsonObject((object) ['event_id' => $f['event'], 'source_key' => 'referral:'.$this->f['participant'], 'authority_reference' => $reference]);
    $ids = new OperationIds;
    $op = ($this->op)();
    $call = function ($operation) use ($f, $reference) {
        $ids = new OperationIds;

        return (new Transactions($this->db))->run($operation, function ($scope) use ($f, $reference, $ids) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$f['referrer']], [$f['root']]);

            return $this->service->postReferralInTransaction($scope, $locks, $f['event'], $reference, $ids);
        });
    };
    expect(fn () => $call($op))->toThrow(ApplicationError::class, 'policy_pending');
    ($this->approve)('referral.post', $reference, $intent);
    $first = $call($op);
    expect($first->customer_id)->toBe($f['referrer'])->and($first->signed_suns)->toBe(2)->and($first->business_date->format('Y-m-d'))->toBe('2026-09-27');
    expect($call($op)->id)->toBe($first->id);
    // New outer invocation needs its own stable IDs; original source still cannot post twice.
    $ids = new OperationIds;
    expect($call(($this->op)())->id)->toBe($first->id);
    expect(fn () => $call(($this->op)($op->operationKey, new JsonObject((object) ['changed' => true]))))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('sun_transactions')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
    expect(DB::table('referral_bonus_days')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0);
});

it('lets the outer owner commit referral outputs together and rolls back a missing output at commit', function () {
    $f = s3Referral($this->f, $this->operator);
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($f) {
        app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$f['referrer']], [$f['root']]);
        $scope->connection->table('referral_reward_events')->where('id', $f['event'])->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']);
    }))->toThrow(PDOException::class);
    expect(DB::table('referral_reward_events')->value('processing_status'))->toBe('Pending');
    $reference = 'confirmed-enable';
    ($this->approve)('referral.post', $reference, new JsonObject((object) ['event_id' => $f['event'], 'source_key' => 'referral:'.$this->f['participant'], 'authority_reference' => $reference]));
    $ids = new OperationIds;
    (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($f, $reference, $ids) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$f['referrer']], [$f['root']]);
        $this->service->postReferralInTransaction($scope, $locks, $f['event'], $reference, $ids);
        $scope->connection->table('referral_reward_events')->where('id', $f['event'])->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']);
    });
    expect(DB::table('referral_reward_events')->value('processing_status'))->toBe('Succeeded');
});

it('rejects stale incomplete and cross-transaction lock contexts', function () {
    s3Travel($this->f, $this->operator);
    $saved = null;
    (new Transactions($this->db))->run(($this->op)(), function ($scope) use (&$saved) {
        $saved = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], []);
    });
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), fn ($scope) => $this->service->postOwnInTransaction($scope, $saved, $this->f['participant'], 'completion:'.$this->f['participant'], new OperationIds)))->toThrow(LogicException::class);
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) {
        $locks = app(FinancialContext::class)->lockSet($scope, [], [$this->f['customer']]);
        $this->service->postOwnInTransaction($scope, $locks, $this->f['participant'], 'completion:'.$this->f['participant'], new OperationIds);
    }))->toThrow(LogicException::class);
    expect(DB::table('sun_transactions')->count())->toBe(0);
});

it('serializes competing debits and rechecks funds after the first commit', function () {
    s3Credit($this->f, $this->operator, 4);
    config(['database.connections.s3_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s3_competitor');
    $other->statement("SET lock_timeout='100ms'");
    $second = ($this->redemption)(3);
    $rival = new LittleSunService(new ServiceEvidence($other, app(AuditWriter::class)),
        app(ServiceAccess::class), app(FinancialContext::class),
        new SettingsService(new ServiceEvidence($other, app(AuditWriter::class)), app(PostgresLocks::class), app(ServiceAccess::class)),
        $this->authority, app(AuditWriter::class), app(NotificationService::class));
    $ids = new OperationIds;
    $operation = ($this->op)();
    $compete = fn () => (new Transactions($other))->run($operation, function ($scope) use ($rival, $second, $ids) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$second->bookingId], [$second->ownerId]);

        return $rival->redeemInTransaction($scope, $locks, $second, $ids);
    });
    $observed = false;
    DB::listen(function ($query) use (&$observed, $compete) {
        if (! $observed && $query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "sun_redemption_allocations"')) {
            $observed = true;
            expect($compete)->toThrow(QueryException::class, '55P03');
        }
    });
    ($this->redeem)(($this->redemption)(3));
    expect($observed)->toBeTrue();
    expect($compete)->toThrow(ApplicationError::class, 'insufficient_suns');
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('1');
    expect(DB::table('sun_redemption_allocations')->count())->toBe(1);
});

it('holds the value lock through redemption and rolls back incomplete allocations at commit', function () {
    s3Credit($this->f, $this->operator);
    config(['database.connections.s3_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s3_competitor');
    $observed = false;
    DB::listen(function ($query) use ($other, &$observed) {
        if (! $observed && str_starts_with($query->sql, 'insert into "sun_redemption_allocations"')) {
            $observed = true;
            $other->transaction(function () use ($other) {
                expect($other->selectOne("SELECT pg_try_advisory_xact_lock(hashtextextended('tourism.schema.setting.sun_nzd_value',0)) AS acquired")->acquired)->toBeFalse();
            });
            DB::table('booking_participants')->where('id', $this->f['participant'])->update(['suns_used_total' => 99]);
        }
    });
    // A final post-call corruption exercises the deferred guard at actual commit.
    $command = ($this->redemption)();
    $ids = new OperationIds;
    $before = DB::table('audit_logs')->count();
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($command, $ids) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$command->bookingId], [$command->ownerId]);
        $this->service->redeemInTransaction($scope, $locks, $command, $ids);
        DB::table('booking_participants')->where('id', $this->f['participant'])->update(['suns_used_total' => 99]);
    }))->toThrow(PDOException::class);
    expect($observed)->toBeTrue()->and(DB::table('sun_redemption_allocations')->count())->toBe(0);
    expect(DB::table('audit_logs')->count())->toBe($before)->and(DB::table('notifications')->count())->toBe(0);
});

it('keeps spending authority unavailable after the referral-only integration', function () {
    s3Credit($this->f, $this->operator);
    app()->forgetInstance(SunAuthority::class);
    expect(app(SunAuthority::class))->toBeInstanceOf(ReferralSunAuthority::class);
    $this->service = app(LittleSunService::class);
    expect(fn () => ($this->redeem)(($this->redemption)()))->toThrow(ApplicationError::class, 'policy_pending');
    expect(DB::table('sun_redemption_allocations')->count())->toBe(0);
});

it('reuses one complete lock set for multiple posting collaborators in the owning transaction', function () {
    s3DailyTravel($this->f, $this->operator);
    $other = s3Booking($this->operator, $this->f['customer']);
    s3DailyTravel($other, $this->operator);
    $ids = new OperationIds;
    $result = (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($other, $ids) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$other['booking'], $this->f['booking']], [$this->f['customer']]);

        return [
            s3DailyPost($scope, $locks, $this->f, 'completion:'.$this->f['participant'], $ids)->id,
            s3DailyPost($scope, $locks, $other, 'completion:'.$other['participant'], $ids)->id,
        ];
    });
    expect($result[0])->not->toBe($result[1]);
    expect($this->service->balance($this->actor, $this->f['customer']))->toBe('8');
    expect(DB::table('notifications')->count())->toBe(4);
});

it('keeps exact independent multi-Participant allocations without a payment or cash-price formula', function () {
    s3Credit($this->f, $this->operator);
    $participant = DB::table('booking_participants')->where('id', $this->f['participant'])->first();
    $second = s3Insert('booking_participants', array_diff_key((array) $participant, ['id' => true]));
    // Same Customer may have distinct first-class Participant records; no disposable pivot or inferred pooling.
    $command = new Redemption($this->f['booking'], $this->f['customer'], 'two explicit allocations', [$this->f['participant'] => 3, $second => 3], 'specific approved source');
    ($this->approve)('redemption', $command->authorityReference, $command->json());
    $entry = ($this->redeem)($command);
    expect($entry->signed_suns)->toBe(-6)->and($entry->nzd_amount_snapshot)->toBe('2.02');
    expect(DB::table('sun_redemption_allocations')->pluck('sun_discount_amount')->all())->toBe(['1.01', '1.01']);
    expect(DB::table('booking_participants')->pluck('cash_amount')->all())->toBe(['120.00', '120.00']);
    expect(DB::table('payments')->count())->toBe(0);
});

it('resumes the same approved unfinished return without replacing its decision or reservation', function () {
    $this->clock->at = CarbonImmutable::parse('2026-09-15');
    s3Credit($this->f, $this->operator);
    ($this->redeem)(($this->redemption)());
    $allocation = DB::table('sun_redemption_allocations')->value('id');
    $op = ($this->op)();
    $audit = s3Cancel($this->f, $this->operator, $op->operationKey);
    $id = s3Insert('sun_returns', ['original_allocation_id' => $allocation, 'cancellation_audit_id' => $audit, 'operation_key' => $op->operationKey, 'return_suns' => 2,
        'confirmed_by' => $this->operator, 'confirmed_at' => '2026-09-15', 'reason' => 'Approved return', 'status' => 'Failed', 'failure_information' => 'Earlier attempt failed']);
    $entry = $this->service->returnSuns($op, new ReturnDecision($allocation, 2, $audit, 'Approved return'));
    expect($entry->sun_return_id)->toBe($id)->and(DB::table('sun_returns')->count())->toBe(1);
    expect(DB::table('sun_returns')->value('status'))->toBe('Succeeded')->and(DB::table('sun_returns')->value('failure_information'))->toBeNull();
    expect(DB::table('audit_logs')->where('entity_id', $id)->where('action', 'suns.return-executed')->exists())->toBeTrue();
});

it('serializes competing returns against the original allocation and prevents over-return after commit', function () {
    $this->clock->at = CarbonImmutable::parse('2026-09-15');
    s3Credit($this->f, $this->operator);
    ($this->redeem)(($this->redemption)());
    $allocation = DB::table('sun_redemption_allocations')->value('id');
    $first = ($this->op)();
    $second = ($this->op)();
    $audit1 = s3Cancel($this->f, $this->operator, $first->operationKey);
    $audit2 = s3Cancel($this->f, $this->operator, $second->operationKey);
    config(['database.connections.s3_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s3_competitor');
    $other->statement("SET lock_timeout='100ms'");
    $rival = new LittleSunService(new ServiceEvidence($other, app(AuditWriter::class)), app(ServiceAccess::class),
        app(FinancialContext::class), app(SettingsService::class), $this->authority, app(AuditWriter::class), app(NotificationService::class));
    $compete = fn () => $rival->returnSuns($second, new ReturnDecision($allocation, 2, $audit2, 'Second explicit return'));
    $observed = false;
    DB::listen(function ($query) use (&$observed, $compete) {
        if (! $observed && $query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "sun_returns"')) {
            $observed = true;
            expect($compete)->toThrow(QueryException::class, '55P03');
        }
    });
    $this->service->returnSuns($first, new ReturnDecision($allocation, 2, $audit1, 'First explicit return'));
    expect($observed)->toBeTrue();
    expect($compete)->toThrow(ApplicationError::class, 'sun_return_exceeds_allocation');
    expect(DB::table('sun_returns')->count())->toBe(1);
    expect(DB::table('sun_transactions')->where('transaction_type', 'redemption_refund')->sum('signed_suns'))->toBe(2);
});

it('requires the successful return and ledger pair at actual commit and rolls all evidence back', function () {
    $this->clock->at = CarbonImmutable::parse('2026-09-15');
    s3Credit($this->f, $this->operator);
    ($this->redeem)(($this->redemption)());
    $allocation = DB::table('sun_redemption_allocations')->value('id');
    $op = ($this->op)();
    $audit = s3Cancel($this->f, $this->operator, $op->operationKey);
    $before = DB::table('audit_logs')->count();
    $injected = false;
    DB::listen(function ($query) use (&$injected, $allocation, $op) {
        if (! $injected && str_starts_with($query->sql, 'insert into "sun_returns"')) {
            $injected = true;
            $pairAudit = s3Insert('audit_logs', ['entity_type' => 'BookingParticipant', 'entity_id' => $this->f['participant'], 'action' => 'cancel', 'actor_kind' => 'Operator', 'performed_by' => $this->operator, 'performed_at' => '2026-09-14', 'reason' => 'Fixture pair evidence', 'operation_key' => $op->operationKey.':invalid']);
            s3Insert('sun_returns', ['original_allocation_id' => $allocation, 'cancellation_audit_id' => $pairAudit, 'operation_key' => $op->operationKey.':invalid',
                'return_suns' => 1, 'confirmed_by' => $this->operator, 'confirmed_at' => '2026-09-15', 'reason' => 'Injected invalid pair', 'status' => 'Succeeded', 'executed_at' => '2026-09-15']);
        }
    });
    expect(fn () => $this->service->returnSuns($op, new ReturnDecision($allocation, 1, $audit, 'Approved')))->toThrow(PDOException::class);
    expect($injected)->toBeTrue()->and(DB::table('sun_returns')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe($before);
});

it('rolls referral posting and its audit back if the outbox cannot persist', function () {
    $f = s3Referral($this->f, $this->operator);
    $reference = 'verified';
    ($this->approve)('referral.post', $reference, new JsonObject((object) ['event_id' => $f['event'], 'source_key' => 'referral:'.$this->f['participant'], 'authority_reference' => $reference]));
    $before = DB::table('audit_logs')->count();
    $ids = new OperationIds;
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            throw new RuntimeException('outbox failed');
        }
    });
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($f, $reference, $ids) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$f['referrer']], [$f['root']]);
        $this->service->postReferralInTransaction($scope, $locks, $f['event'], $reference, $ids);
    }))->toThrow(RuntimeException::class, 'outbox failed');
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe($before);
});

it('requires the first referral bonus alongside its ledger output without creating the bonus itself', function () {
    $f = s3Referral($this->f, $this->operator, true);
    $reference = 'enabled-first-event';
    ($this->approve)('referral.post', $reference, new JsonObject((object) ['event_id' => $f['event'], 'source_key' => 'referral:'.$this->f['participant'], 'authority_reference' => $reference]));
    $settle = function (bool $bonus) use ($f, $reference) {
        $ids = new OperationIds;

        return (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($f, $reference, $bonus, $ids) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$this->f['booking']], [$f['referrer']], [$f['root']]);
            $entry = $this->service->postReferralInTransaction($scope, $locks, $f['event'], $reference, $ids);
            if ($bonus) {
                s3Insert('referral_bonus_days', ['beneficiary_customer_id' => $f['referrer'], 'referred_customer_id_snapshot' => $this->f['customer'],
                    'relationship_history_id' => $f['history'], 'referral_reward_event_id' => $f['event'], 'effective_date' => '2026-09-27', 'validity_status' => 'Valid', 'source_key' => 'first:'.$f['event']]);
            }
            DB::table('referral_reward_events')->where('id', $f['event'])->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']);

            return $entry;
        });
    };
    expect(fn () => $settle(false))->toThrow(PDOException::class);
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
    expect($settle(true)->signed_suns)->toBe(2);
    expect(DB::table('referral_bonus_days')->value('effective_date'))->toBe('2026-09-27');
});
