<?php

use App\Enums\AuditActorKind;
use App\Enums\TravelSourceType;
use App\Enums\ValidityStatus;
use App\Services\GuestMatchingService;
use App\Services\HistoricalTravelService;
use App\Services\ManualVipGrantService;
use App\Services\MembershipService;
use App\Services\SettingsService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\Commands\HistoricalFact;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses()->group('services', 's1');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('S1 requires isolated owner setup.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    $this->db = DB::connection();
    $this->clock = new class implements Clock
    {
        public CarbonImmutable $at;

        public function __construct()
        {
            $this->at = CarbonImmutable::parse('2026-09-15T00:00:00Z');
        }

        public function now(): CarbonImmutable
        {
            return $this->at;
        }
    };
    $this->operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $this->operator, 'display_name' => 'Verified Admin', 'role_reference' => 'Admin']);
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Historical Guest', 'phone' => '021234567']);
    $this->actor = new ActorContext(AuditActorKind::Operator, $this->operator);
    $this->op = fn (?string $key = null, ?ActorContext $actor = null) => new OperationContext($key ?? (string) Str::uuid(), $actor ?? $this->actor,
        's1-v1', new JsonObject((object) []), $this->clock);
    $this->facts = fn (int $count) => array_map(fn ($day) => new HistoricalFact('verified-register', 'record-'.$day,
        BusinessDate::parse(sprintf('2026-09-%02d', $day)), TravelSourceType::HistoricalImport, 'Admin verified original register'), range(1, $count));
    $this->membership = app(MembershipService::class);
    $this->history = app(HistoricalTravelService::class);
    $this->grants = app(ManualVipGrantService::class);
    $this->settings = app(SettingsService::class);
    $this->matching = app(GuestMatchingService::class);
    $this->validateProof = function (string $proof, string $email = 'guest@example.test', ?string $customer = null) {
        $customer ??= $this->customer;

        return (new Transactions($this->db))->run(($this->op)(), function ($scope) use ($proof, $email, $customer) {
            (new PostgresLocks)->customers($scope, [$customer]);

            return $this->matching->validateApprovalInTransaction($scope, $proof, $customer, $email);
        });
    };
});

it('evaluates and durably replays a no-change decision without registration or benefits', function () {
    $first = $this->membership->reevaluateCustomer(($this->op)(), $this->customer, 'Initial review');
    $op = ($this->op)();
    $noop = $this->membership->reevaluateCustomer($op, $this->customer, 'Refresh');
    expect($first->decision->new_level)->toBe('Normal')->and($noop->history_ids)->toBe([]);
    $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)(12), 'Verified register');
    $this->clock->at = $this->clock->at->addDay();
    $replay = $this->membership->reevaluateCustomer($op, $this->customer, 'Refresh');
    expect($replay)->toEqual($noop)->and(DB::table('membership_history')->count())->toBe(2)
        ->and(DB::table('customers')->value('registered_at'))->toBeNull()->and(DB::table('customers')->value('member_status'))->toBeNull()
        ->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('referral_reward_events')->count())->toBe(0);
    expect(fn () => $this->membership->reevaluateCustomer($op, $this->customer, 'Changed intent'))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('records membership in the callers transaction and rolls everything back on owner failure', function () {
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), function ($scope) {
        (new PostgresLocks)->customers($scope, [$this->customer]);
        $this->membership->recordChangeInTransaction($scope, $this->customer, 'Caller evaluation', new OperationIds);
        expect($scope->connection->transactionLevel())->toBe(1)->and(DB::table('audit_logs')->count())->toBe(1);
        throw new RuntimeException('owner failure');
    }))->toThrow(RuntimeException::class, 'owner failure');
    expect(DB::table('membership_history')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), fn () => $this->membership->reevaluateCustomer(($this->op)(), $this->customer, 'Nested')))
        ->toThrow(LogicException::class);
});

it('rejects unauthorized evaluation and administrative writes without inventing staff powers', function () {
    DB::table('operators')->where('id', $this->operator)->update(['role_reference' => 'Guide']);
    foreach ([
        fn () => $this->membership->reevaluateCustomer(($this->op)(), $this->customer, 'Review'),
        fn () => $this->settings->appendSunValueVersion(($this->op)(), '1', 'Change'),
        fn () => $this->matching->reviewCandidates($this->actor, customerId: $this->customer),
        fn () => $this->matching->approveLink(($this->op)(), $this->customer, 'guest@example.test', 'Verified'),
        fn () => $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2026-09-15'), 'Grant', 'History'),
        fn () => $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)(1), 'Import'),
    ] as $attempt) {
        expect($attempt)->toThrow(ApplicationError::class, 'forbidden');
    }
    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('counts distinct actual dates immediately at eleven to twelve without discarding source evidence', function () {
    $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)(11), 'First eleven');
    expect(DB::table('membership_history')->value('new_level'))->toBe('Normal');
    $sameDay = new HistoricalFact('independent-register', 'same-day', BusinessDate::parse('2026-09-01'), TravelSourceType::ManualVerifiedHistory, 'Independent evidence');
    $this->history->importVerifiedFacts(($this->op)(), $this->customer, [$sameDay], 'Same date');
    expect(DB::table('travel_day_facts')->count())->toBe(12)->and(DB::table('membership_history')->count())->toBe(1);
    $this->history->importVerifiedFacts(($this->op)(), $this->customer, [($this->facts)(12)[11]], 'Twelfth date');
    $latest = DB::table('membership_history')->orderByDesc('recorded_at')->first();
    expect($latest->new_level)->toBe('VIP')->and($latest->actual_travel_days)->toBe(12)->and($latest->referral_bonus_days)->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(1);
});

it('reuses verified source facts and rejects changed source evidence and cross-owner reuse', function () {
    $op = ($this->op)();
    $facts = ($this->facts)(2);
    $first = $this->history->importVerifiedFacts($op, $this->customer, $facts, 'Import');
    $replay = $this->history->importVerifiedFacts($op, $this->customer, array_reverse($facts), 'Import');
    expect(array_column($replay, 'id'))->toBe(array_column($first, 'id'));
    $this->history->importVerifiedFacts(($this->op)(), $this->customer, $facts, 'Retry separate batch');
    expect(DB::table('travel_day_facts')->count())->toBe(2);
    expect(fn () => $this->history->importVerifiedFacts($op, $this->customer, $facts, 'Different'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $other = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $other, 'display_name' => 'Other']);
    expect(fn () => $this->history->importVerifiedFacts(($this->op)(), $other, $facts, 'Wrong owner'))->toThrow(ApplicationError::class, 'historical_source_conflict');
    $changed = new HistoricalFact('verified-register', 'record-1', BusinessDate::parse('2026-09-01'), TravelSourceType::HistoricalImport, 'Different source evidence');
    expect(fn () => $this->history->importVerifiedFacts(($this->op)(), $this->customer, [$changed], 'Changed'))->toThrow(ApplicationError::class, 'historical_source_conflict');
});

it('refuses unsupported or unverified historical inputs atomically', function () {
    expect(fn () => new HistoricalFact('register', 'id', BusinessDate::parse('2026-09-01'), TravelSourceType::SystemTrip, 'Evidence'))->toThrow(ApplicationError::class);
    expect(fn () => new HistoricalFact('register', 'id', BusinessDate::parse('2026-09-01'), TravelSourceType::HistoricalImport, ''))->toThrow(InvalidArgumentException::class);
    $future = new HistoricalFact('register', 'future', BusinessDate::parse('2026-09-16'), TravelSourceType::HistoricalImport, 'Evidence');
    expect(fn () => $this->history->importVerifiedFacts(($this->op)(), $this->customer, [$future], 'Import'))->toThrow(ApplicationError::class, 'future_travel_fact');
    $invalid = new HistoricalFact('register', 'owner', BusinessDate::parse('2026-09-01'), TravelSourceType::HistoricalImport, 'Evidence', (string) Str::uuid());
    expect(fn () => $this->history->importVerifiedFacts(($this->op)(), $this->customer, [$invalid], 'Import'))->toThrow(ApplicationError::class, 'participant_ownership_conflict');
    expect(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('corrects canonical evidence with same-transaction protected-field audit and current reevaluation', function () {
    $facts = $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)(12), 'Import');
    $original = $facts[0];
    $op = ($this->op)();
    $this->clock->at = $this->clock->at->addMinute();
    $result = $this->history->correctCanonicalFact($op, $original->id, BusinessDate::parse('2025-09-01'), null, ValidityStatus::Valid, 'Verified corrected year', 'Clerical correction');
    expect($result->id)->toBe($original->id)->and($result->source_key)->toBe($original->source_key)
        ->and($result->travel_date->format('Y-m-d'))->toBe('2025-09-01')
        ->and(DB::table('membership_history')->orderByDesc('recorded_at')->value('new_level'))->toBe('Normal');
    $audit = DB::table('audit_logs')->where('action', 'history.fact-correction')->first();
    $after = json_decode($audit->after_values);
    expect($after->_schema_xact_id)->not->toBeEmpty()->and($after->travel_date)->toBe('2025-09-01')
        ->and($after->review_impacts->requires_review)->toBeFalse();
    $this->clock->at = $this->clock->at->addDay();
    $replay = $this->history->correctCanonicalFact($op, $original->id, BusinessDate::parse('2025-09-01'), null, ValidityStatus::Valid, 'Verified corrected year', 'Clerical correction');
    expect($replay->verified_at)->toEqual($result->verified_at)->and(DB::table('travel_day_facts')->count())->toBe(12)
        ->and(DB::table('sun_transactions')->count())->toBe(0);
    expect(fn () => $this->history->correctCanonicalFact($op, $original->id, BusinessDate::parse('2025-09-02'), null, ValidityStatus::Valid, 'Verified corrected year', 'Clerical correction'))
        ->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('grants explicit historical VIP with clamped Auckland dates and durable replay', function () {
    $this->clock->at = CarbonImmutable::parse('2024-02-29T00:00:00Z');
    $op = ($this->op)();
    $start = BusinessDate::parse('2024-02-29');
    $grant = $this->grants->grant($op, $this->customer, $start, '客服 explicit grant', 'Verified historical Customer');
    expect($grant->effective_from->toIso8601String())->toBe('2024-02-28T11:00:00+00:00')
        ->and($grant->expires_at->toIso8601String())->toBe('2025-02-27T11:00:00+00:00')
        ->and(DB::table('membership_history')->value('qualification_source'))->toBe('rolling')
        ->and(DB::table('customers')->value('member_status'))->toBeNull()->and(DB::table('travel_day_facts')->count())->toBe(0);
    $this->clock->at = CarbonImmutable::parse('2025-03-01T00:00Z');
    expect($this->grants->grant($op, $this->customer, $start, '客服 explicit grant', 'Verified historical Customer')->id)->toBe($grant->id)
        ->and(DB::table('manual_vip_grants')->count())->toBe(1);
    expect(fn () => $this->grants->grant($op, $this->customer, $start, 'Changed', 'Verified historical Customer'))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('holds unconfirmed grant backdating and repeat powers and rejects premature expiry', function () {
    expect(fn () => $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2026-09-14'), 'Backdate', 'Evidence'))->toThrow(ApplicationError::class, 'policy_pending');
    $grant = $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2026-09-15'), 'Grant', 'Evidence');
    expect(fn () => $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2026-10-01'), 'Repeat', 'Evidence'))->toThrow(ApplicationError::class, 'policy_pending');
    expect(fn () => $this->grants->evaluateExpiry(($this->op)(), $grant->id))->toThrow(ApplicationError::class, 'grant_not_expired');
    expect(DB::table('manual_vip_grants')->count())->toBe(1);
});

it('resumes rolling at exclusive expiry and records source change even when VIP persists', function (int $days, string $level) {
    $this->clock->at = CarbonImmutable::parse('2025-09-15T00:00Z');
    $grant = $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2025-09-15'), 'Grant', 'Historical evidence');
    $this->clock->at = CarbonImmutable::parse('2026-09-14T00:00Z');
    $this->membership->reevaluateCustomer(($this->op)(), $this->customer, 'Observe already-authorized grant before expiry');
    if ($days > 0) {
        $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)($days), 'Recent verified history');
    }
    $this->clock->at = $grant->expires_at;
    $op = ($this->op)();
    $result = $this->grants->evaluateExpiry($op, $grant->id);
    expect($result->decision->new_level)->toBe($level)->and($result->decision->qualification_source)->toBe('rolling')
        ->and(DB::table('membership_history')->where('operation_key', $op->operationKey)->where('change_type', 'qualification_source')->count())->toBe(1);
    $this->clock->at = $this->clock->at->addYear();
    expect($this->grants->evaluateExpiry($op, $grant->id))->toEqual($result)
        ->and(DB::table('manual_vip_grants')->value('revoked_at'))->toBeNull();
})->with([[0, 'Normal'], [12, 'VIP']]);

it('versions exact values, selects by instant and replays the original version', function () {
    $at = $this->clock->at;
    expect(fn () => $this->settings->effectiveSunValue($at))->toThrow(ApplicationError::class, 'missing_effective_sun_value');
    $first = $this->settings->appendSunValueVersion(($this->op)(), '1.00', 'Frozen baseline');
    $this->clock->at = $at->addMinute();
    $op = ($this->op)();
    $second = $this->settings->appendSunValueVersion($op, '0.12', 'Authorized value');
    expect($second->value)->toBe('0.120000')->and($second->version)->toBe(2)
        ->and($this->settings->effectiveSunValue($at)->id)->toBe($first->id);
    $this->clock->at = $at->addMinutes(2);
    $this->settings->appendSunValueVersion(($this->op)(), '2', 'Later value');
    expect($this->settings->appendSunValueVersion($op, '0.12', 'Authorized value')->id)->toBe($second->id)
        ->and(DB::table('system_settings')->count())->toBe(3)->and(DB::table('audit_logs')->count())->toBe(3);
    expect(fn () => $this->settings->appendSunValueVersion($op, '0.4', 'Authorized value'))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('rejects inexact invalid and conflicting settings without choosing spending policy', function () {
    foreach ([0.5, 'NaN', 'Infinity', '0', '-1', '0.1234567'] as $value) {
        expect(fn () => $this->settings->appendSunValueVersion(($this->op)(), $value, 'Invalid'))->toThrow(InvalidArgumentException::class);
    }
    $this->settings->appendSunValueVersion(($this->op)(), '1', 'Baseline');
    expect(fn () => $this->settings->appendSunValueVersion(($this->op)(), '2', 'Same instant'))->toThrow(ApplicationError::class, 'setting_effective_time_conflict');
    expect(DB::table('system_settings')->count())->toBe(1)->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('returns exact Guest candidates with explicit ambiguity and no matching side effects', function () {
    expect($this->matching->reviewCandidates($this->actor, name: 'Historical Guest')->outcome)->toBe('Candidate')
        ->and($this->matching->reviewCandidates($this->actor, name: 'historical guest')->outcome)->toBe('NoMatch');
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Historical Guest', 'phone' => '021234567']);
    $review = $this->matching->reviewCandidates($this->actor, name: 'Historical Guest', phone: '021234567');
    expect($review->outcome)->toBe('Ambiguous')->and($review->total)->toBe(2)
        ->and($this->matching->reviewCandidates($this->actor, customerId: $this->customer)->outcome)->toBe('Candidate')
        ->and(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('auth_accounts')->count())->toBe(0);
});

it('approves a verified Guest without enrollment and validates bound expiring proof in the caller transaction', function () {
    $op = ($this->op)();
    $proof = $this->matching->approveLink($op, $this->customer, 'Guest@Example.Test', 'Explicit person verification');
    $result = ($this->validateProof)($proof);
    $this->clock->at = $this->clock->at->addMinutes(20);
    $replay = $this->matching->approveLink($op, $this->customer, 'guest@example.test', 'Explicit person verification');
    expect(($this->validateProof)($replay))->toEqual($result)->and(DB::table('audit_logs')->count())->toBe(1)
        ->and(DB::table('customers')->value('registered_at'))->toBeNull()->and(DB::table('auth_accounts')->count())->toBe(0);
    expect(fn () => $this->matching->approveLink($op, $this->customer, 'other@example.test', 'Explicit person verification'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => ($this->validateProof)($proof, 'wrong@example.test'))->toThrow(ApplicationError::class, 'invalid_guest_approval');
    expect(fn () => ($this->validateProof)($proof.'tamper'))->toThrow(ApplicationError::class, 'invalid_guest_approval');
    $this->clock->at = $this->clock->at->addMinutes(10);
    expect(fn () => ($this->validateProof)($proof))->toThrow(ApplicationError::class, 'guest_approval_expired');
});

it('requires explicit Guest evidence and rechecks account ownership before accepting an approval', function () {
    expect(fn () => $this->matching->approveLink(($this->op)(), $this->customer, 'guest@example.test', ''))->toThrow(InvalidArgumentException::class);
    $proof = $this->matching->approveLink(($this->op)(), $this->customer, 'guest@example.test', 'Verified person');
    DB::table('auth_accounts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $this->customer, 'email' => 'guest@example.test', 'password' => 'hashed-fixture']);
    expect(fn () => ($this->validateProof)($proof))->toThrow(ApplicationError::class, 'guest_link_requires_review');
});

it('rolls back grant history audit and outbox together when notification persistence fails', function () {
    Queue::fake();
    Mail::fake();
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            throw new RuntimeException('outbox persistence failed');
        }
    });
    expect(fn () => $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2026-09-15'), 'Grant', 'Historical evidence'))
        ->toThrow(RuntimeException::class, 'outbox persistence failed');
    foreach (['manual_vip_grants', 'membership_history', 'notifications', 'audit_logs'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
});

it('serializes actual membership writes on the Customer and samples time after the lock', function () {
    config(['database.connections.s1_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s1_competitor');
    $observed = false;
    $this->clock->at = CarbonImmutable::parse('2026-09-14T11:59:59Z');
    DB::listen(function ($query) use ($other, &$observed) {
        if ($query->connectionName === 'pgsql_runtime' && str_contains($query->sql, '"customers"') && str_contains($query->sql, 'for update')) {
            $other->beginTransaction();
            try {
                expect(fn () => $other->select('SELECT id FROM customers WHERE id=? FOR UPDATE NOWAIT', [$this->customer]))
                    ->toThrow(QueryException::class);
            } finally {
                $other->rollBack();
            }
            $observed = true;
            $this->clock->at = CarbonImmutable::parse('2026-09-14T12:00:00Z');
        }
    });
    $result = $this->membership->reevaluateCustomer(($this->op)(), $this->customer, 'Cross midnight');
    expect($observed)->toBeTrue()->and($result->decision->evaluated_on)->toBe('2026-09-15');
    DB::purge('s1_competitor');
});

it('serializes actual setting writes using the shared S0 advisory namespace', function () {
    config(['database.connections.s1_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s1_competitor');
    $observed = false;
    DB::listen(function ($query) use ($other, &$observed) {
        if ($query->connectionName === 'pgsql_runtime' && str_contains($query->sql, 'pg_advisory_xact_lock(')) {
            $other->transaction(function () use ($other) {
                expect($other->selectOne("SELECT pg_try_advisory_xact_lock_shared(hashtextextended('tourism.schema.setting.sun_nzd_value', 0)) AS acquired")->acquired)->toBeFalse();
            });
            $observed = true;
        }
    });
    $this->settings->appendSunValueVersion(($this->op)(), '1', 'Baseline');
    expect($observed)->toBeTrue();
    DB::purge('s1_competitor');
});

it('retries the whole S1 operation with stable fact identity and no duplicated audit or outbox', function () {
    $attempts = 0;
    $ids = [];
    DB::listen(function ($query) use (&$attempts, &$ids) {
        if ($query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "manual_vip_grants"')) {
            $ids[] = $query->bindings[0];
            $attempts++;
            if ($attempts < 3) {
                $query->connection->statement("DO $$ BEGIN RAISE EXCEPTION 'retry fixture' USING ERRCODE='40001'; END $$");
            }
        }
    });
    $grant = $this->grants->grant(($this->op)(), $this->customer, BusinessDate::parse('2026-09-15'), 'Grant', 'Verified history');
    expect($attempts)->toBe(3)->and(array_unique($ids))->toBe([$grant->id])
        ->and(DB::table('manual_vip_grants')->count())->toBe(1)->and(DB::table('membership_history')->count())->toBe(1)
        ->and(DB::table('audit_logs')->count())->toBe(2)->and(DB::table('notifications')->count())->toBe(1);
});

it('rolls back a historical correction and its audit if current-change outbox persistence fails', function () {
    $facts = $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)(12), 'Import');
    $original = $facts[0];
    $auditCount = DB::table('audit_logs')->count();
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            throw new RuntimeException('outbox failure');
        }
    });
    expect(fn () => $this->history->correctCanonicalFact(($this->op)(), $original->id, BusinessDate::parse('2025-01-01'), null, ValidityStatus::Valid, 'Verified correction', 'Wrong year'))
        ->toThrow(RuntimeException::class, 'outbox failure');
    expect($original->refresh()->travel_date->format('Y-m-d'))->toBe($original->getRawOriginal('travel_date'))
        ->and($original->correction_reference)->toBeNull()->and(DB::table('audit_logs')->count())->toBe($auditCount)
        ->and(DB::table('membership_history')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
});

it('keeps the date qualifying when one independent historical source is invalidated', function () {
    $facts = $this->history->importVerifiedFacts(($this->op)(), $this->customer, ($this->facts)(12), 'Import');
    $date = $facts[0]->travel_date->format('Y-m-d');
    $extra = new HistoricalFact('independent', 'duplicate-date', BusinessDate::parse($date), TravelSourceType::ManualVerifiedHistory, 'Independent verification');
    $this->history->importVerifiedFacts(($this->op)(), $this->customer, [$extra], 'Independent');
    $this->history->correctCanonicalFact(($this->op)(), $facts[0]->id, BusinessDate::parse($date), null, ValidityStatus::Invalid, 'Evidence withdrawn', 'Invalid source');
    $result = $this->membership->reevaluateCustomer(($this->op)(), $this->customer, 'Current review');
    expect($result->decision->actual_travel_days)->toBe(12)->and($result->decision->new_level)->toBe('VIP')
        ->and(DB::table('travel_day_facts')->count())->toBe(13)->and(DB::table('membership_history')->count())->toBe(1);
});

it('rolls back setting and Guest approval writes when their audit fails', function () {
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "audit_logs"')) {
            throw new RuntimeException('audit failure');
        }
    });
    expect(fn () => $this->settings->appendSunValueVersion(($this->op)(), '1', 'Baseline'))->toThrow(RuntimeException::class, 'audit failure');
    expect(fn () => $this->matching->approveLink(($this->op)(), $this->customer, 'guest@example.test', 'Explicit verification'))->toThrow(RuntimeException::class, 'audit failure');
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('requires current authenticated Customer context without treating Inactive as loss of qualification', function () {
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-09-01T00:00Z', 'member_status' => 'Inactive', 'registration_source' => 'Verified registration']);
    $account = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $account, 'customer_id' => $this->customer, 'email' => 'member@example.test', 'password' => 'fixture', 'email_verified_at' => '2026-09-01T00:00Z']);
    $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $this->customer, initiatingAccountId: $account);
    $result = $this->membership->reevaluateCustomer(($this->op)(actor: $actor), $this->customer, 'Own qualification');
    expect($result->decision->new_level)->toBe('Normal')->and(DB::table('customers')->value('member_status'))->toBe('Inactive');
    DB::table('auth_accounts')->where('id', $account)->update(['disabled_at' => '2026-09-15T00:00Z']);
    expect(fn () => $this->membership->reevaluateCustomer(($this->op)(actor: $actor), $this->customer, 'Disabled'))->toThrow(ApplicationError::class, 'forbidden');
});
