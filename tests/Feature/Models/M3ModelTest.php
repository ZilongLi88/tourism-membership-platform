<?php

use App\Enums\BonusDayOutcome;
use App\Enums\EligibilityOutcome;
use App\Enums\ProcessingStatus;
use App\Enums\ReferralRelationshipStatus;
use App\Enums\ReferralSourceType;
use App\Enums\ValidityStatus;
use App\Models\ManualVipGrant;
use App\Models\ReferralBonusDay;
use App\Models\ReferralRelationship;
use App\Models\ReferralRelationshipHistory;
use App\Models\ReferralRewardEvent;
use App\Models\TravelDayFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('models', 'm3');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('M3 requires the isolated PostgreSQL database and schema owner.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT session_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
});

afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

function m3Fixture(bool $withBonus = true, array $eventOverrides = [], bool $suppliedIds = false): array
{
    $f = m1FixtureWithoutSetting();
    $f['oldReferrer'] = m0Customer();
    $f['referrer'] = m0Customer();
    $id = fn () => $suppliedIds ? ['id' => (string) Str::uuid7()] : [];
    $f['root'] = m1Save(ReferralRelationship::class, ['referred_customer_id' => $f['customer']->id] + $id());
    $ids = array_map(fn ($model) => $model->id, $f);
    $f['initialHistory'] = m1Save(ReferralRelationshipHistory::class, batch5History($ids, [
        'new_referrer_customer_id' => $f['oldReferrer']->id, 'relationship_status' => 'Recorded',
        'submitted_by_customer_id' => null, 'submitted_at' => null, 'confirmed_at' => null, 'effective_from' => null,
    ]));
    $f['history'] = m1Save(ReferralRelationshipHistory::class, batch5History($ids, [
        'version' => 2, 'old_referrer_customer_id' => $f['oldReferrer']->id, 'changed_by' => $f['operator']->id,
        'confirmed_by' => $f['operator']->id, 'source_booking_id' => $f['booking']->id,
    ]) + $id());
    $p = $f['participant'];
    foreach (['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-30',
        'completion_confirmed_by' => $f['operator']->id, 'completion_source_key' => 'completion:'.$p->id] as $key => $value) {
        $p->$key = $value;
    }
    $p->save();
    m1Save(TravelDayFact::class, batch4Fact($ids, ['travel_date' => '2026-09-26']));
    m1Save(TravelDayFact::class, batch4Fact($ids));
    foreach (['first_qualifying_state' => 'FirstConfirmed', 'first_qualifying_participant_id' => $p->id,
        'first_qualifying_completed_on' => '2026-09-27', 'first_qualifying_verified_by' => $f['operator']->id,
        'first_qualifying_verified_at' => '2026-09-30'] as $key => $value) {
        $f['customer']->$key = $value;
    }
    m1AuditedSave($f['customer'], $f['operator']);
    $f['grant'] = m1Save(ManualVipGrant::class, [
        'customer_id' => $f['referrer']->id, 'granted_by' => $f['operator']->id,
        'granted_at' => '2026-09-12 13:00:00', 'effective_from' => '2026-09-12 12:00:00', 'expires_at' => '2027-09-12 12:00:00',
        'reason' => 'Test grant evidence', 'source_key' => (string) Str::uuid(),
    ]);
    $ids = array_map(fn ($model) => $model->id, $f);
    $f['event'] = m1Save(ReferralRewardEvent::class, batch5Event($ids, array_replace([
        'membership_level_snapshot' => 'VIP', 'qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $f['grant']->id,
    ], $eventOverrides)) + $id());
    if ($withBonus) {
        $f['bonus'] = m1Save(ReferralBonusDay::class, batch5Bonus($ids, $f['event']->id) + $id());
    }

    return $f;
}

it('persists each distinct M3 mapping with UUIDv4 guarded keys and only physical observation timestamps', function (string $key, string $class, string $table) {
    $model = m3Fixture()[$key];
    expect($model)->toBeInstanceOf($class)->not->toBeInstanceOf(Pivot::class);
    expect($model->getTable())->toBe($table)->and($model->getKeyName())->toBe('id')
        ->and($model->getKeyType())->toBe('string')->and($model->getIncrementing())->toBeFalse()
        ->and(Str::isUuid($model->id, 4))->toBeTrue()->and($model->usesTimestamps())->toBeFalse()
        ->and($model->getCreatedAtColumn())->toBeNull()->and($model->getUpdatedAtColumn())->toBeNull()
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')->and($model->getGuarded())->toBe(['*'])
        ->and($model->getFillable())->toBe([])->and($model->getTouchedRelations())->toBe([])
        ->and($model->getConnectionName())->toBe('pgsql_runtime')->and((new $class)->getConnectionName())->toBeNull();
    expect(fn () => $model->fill(['id' => (string) Str::uuid()]))->toThrow(MassAssignmentException::class);
    expect($model->getAttributes())->not->toHaveKey('updated_at');
    if (in_array($key, ['root', 'bonus'], true)) {
        expect($model->created_at)->toBeInstanceOf(CarbonImmutable::class);
    } else {
        expect($model->getAttributes())->not->toHaveKey('created_at');
    }
    $original = $model->getRawOriginal();
    $model->save();
    expect($model->refresh()->getRawOriginal())->toBe($original);
})->with([
    ['root', ReferralRelationship::class, 'referral_relationships'],
    ['history', ReferralRelationshipHistory::class, 'referral_relationship_history'],
    ['event', ReferralRewardEvent::class, 'referral_reward_events'],
    ['bonus', ReferralBonusDay::class, 'referral_bonus_days'],
]);

it('covers each approved cast and nullable branch without altering raw snapshot values', function (string $class) {
    $plan = file_get_contents(base_path('tests/Fixtures/Contracts/model-mappings.md'));
    preg_match('/### 5\.\d+\. '.class_basename($class).' → `\w+`\n(.*?)(?=\n### |\n## )/s', $plan, $section);
    preg_match_all('/^\| `([^`]+)` \| (.*?) \|/m', $section[1], $rows, PREG_SET_ORDER);
    $model = new $class;
    foreach ($rows as $row) {
        if ($row[1] === 'string (no cast)') {
            continue;
        }
        $cast = str_ends_with($row[1], '::class') ? 'App\\Enums\\'.substr($row[1], 0, -7) : $row[1];
        preg_match_all('/`(\w+)(\?)?`/', $row[2], $columns, PREG_SET_ORDER);
        foreach ($columns as $column) {
            $field = $column[1];
            expect($model->getCasts()[$field])->toBe($cast);
            if (isset($column[2])) {
                $model->setRawAttributes([$field => null]);
                expect($model->$field)->toBeNull();
            }
            if (enum_exists($cast)) {
                foreach ($cast::cases() as $case) {
                    $model->setRawAttributes([$field => $case->value]);
                    expect($model->$field)->toBe($case)->and($model->toArray()[$field])->toBe($case->value);
                }
                expect(fn () => $model->setAttribute($field, 'unknown-code'))->toThrow(ValueError::class);
            } elseif ($cast === 'boolean') {
                foreach ([true, false] as $value) {
                    $model->setRawAttributes([$field => $value]);
                    expect($model->$field)->toBe($value)->and($model->toArray()[$field])->toBe($value);
                }
            } elseif ($cast === 'integer') {
                $model->setRawAttributes([$field => '2147483647']);
                expect($model->$field)->toBe(2147483647);
            } elseif ($cast === 'decimal:2') {
                $model->setRawAttributes([$field => '999999999999.99']);
                expect($model->$field)->toBe('999999999999.99');
            } elseif ($cast === 'immutable_datetime') {
                $model->setRawAttributes([$field => '2026-09-15 01:02:03.123456+00']);
                expect($model->$field)->toBeInstanceOf(CarbonImmutable::class)->and($model->toArray()[$field])->toBe('2026-09-15T01:02:03.123456Z');
            } elseif ($cast === 'immutable_date:Y-m-d') {
                $model->setRawAttributes([$field => '2024-02-29']);
                expect($model->$field)->toBeInstanceOf(CarbonImmutable::class)->and($model->toArray()[$field])->toBe('2024-02-29');
            } elseif ($cast === 'object') {
                $model->setRawAttributes([$field => '{}']);
                expect($model->$field)->toBeInstanceOf(stdClass::class)->and(json_encode($model->$field))->toBe('{}');
            }
        }
    }
})->with([ReferralRelationship::class, ReferralRelationshipHistory::class, ReferralRewardEvent::class, ReferralBonusDay::class]);

it('navigates all seventeen M3 FK pairs with separate eager-loaded owner graphs', function () {
    $graphs = [m3Fixture(), m3Fixture()];
    $edges = [
        ['root', 'referredCustomer', 'customer', 'referralRelationships'],
        ['history', 'relationship', 'root', 'history'],
        ['history', 'oldReferrer', 'oldReferrer', 'referralHistoryAsOldReferrer'],
        ['history', 'newReferrer', 'referrer', 'referralHistoryAsNewReferrer'],
        ['history', 'sourceBooking', 'booking', 'referralHistory'],
        ['history', 'submittedByCustomer', 'customer', 'submittedReferralHistory'],
        ['history', 'confirmedBy', 'operator', 'confirmedReferralHistory'],
        ['history', 'changedBy', 'operator', 'changedReferralHistory'],
        ['event', 'relationshipHistory', 'history', 'rewardEvents'],
        ['event', 'participant', 'participant', 'referralRewardEvents'],
        ['event', 'referrer', 'referrer', 'referralRewardEventsAsReferrer'],
        ['event', 'referredCustomer', 'customer', 'referralRewardEventsAsReferred'],
        ['event', 'snapshotManualGrant', 'grant', 'referralRewardSnapshots'],
        ['bonus', 'beneficiary', 'referrer', 'referralBonusDays'],
        ['bonus', 'referredCustomer', 'customer', 'referralBonusDaysAsReferred'],
        ['bonus', 'relationshipHistory', 'history', 'bonusDays'],
        ['bonus', 'referralRewardEvent', 'event', 'bonusDay'],
    ];
    foreach ($edges as [$source, $forward, $target, $inverse]) {
        $children = $graphs[0][$source]::with($forward)->findMany(array_map(fn ($f) => $f[$source]->id, $graphs))->keyBy('id');
        $parents = $graphs[0][$target]::with($inverse)->findMany(array_map(fn ($f) => $f[$target]->id, $graphs))->keyBy('id');
        foreach ($graphs as $f) {
            expect($children[$f[$source]->id]->$forward->id)->toBe($f[$target]->id)
                ->and($f[$source]->fresh()->$forward->id)->toBe($f[$target]->id);
            if ($inverse === 'bonusDay') {
                expect($parents[$f[$target]->id]->$inverse->id)->toBe($f[$source]->id);
            } elseif ($inverse === 'history') {
                expect($parents[$f[$target]->id]->$inverse->modelKeys())->toEqualCanonicalizing([$f['initialHistory']->id, $f['history']->id]);
            } else {
                expect($parents[$f[$target]->id]->$inverse->modelKeys())->toBe([$f[$source]->id]);
            }
        }
    }
    expect($graphs[0]['bonus']->referralRewardEvent->participant->booking->departure->tour->id)->toBe($graphs[0]['tour']->id);
    $another = m1Save(ReferralRelationship::class, ['referred_customer_id' => $graphs[0]['customer']->id]);
    expect($graphs[0]['customer']->fresh()->referralRelationships->modelKeys())->toEqualCanonicalizing([$graphs[0]['root']->id, $another->id]);
});

it('preserves nullable evidence and the three-valued first-completion boolean', function () {
    $f = m3Fixture(false, [
        'first_qualifying_state_snapshot' => 'Unknown', 'is_first_qualifying_completion' => null, 'first_completion_source_snapshot' => null,
        'registration_state_snapshot' => 'Guest', 'member_status_snapshot' => null, 'membership_level_snapshot' => null,
        'pre_event_qualifying_days' => null, 'qualification_source_snapshot' => null, 'manual_grant_id_snapshot' => null,
        'reward_rate' => null, 'calculated_suns' => null, 'eligibility_outcome' => 'PendingDecision', 'bonus_day_outcome' => 'PendingDecision',
    ]);
    $history = $f['initialHistory']->load(['oldReferrer', 'sourceBooking', 'submittedByCustomer', 'confirmedBy', 'changedBy']);
    foreach (['oldReferrer', 'sourceBooking', 'submittedByCustomer', 'confirmedBy', 'changedBy'] as $relation) {
        expect($history->$relation)->toBeNull();
    }
    expect($history->effective_from)->toBeNull()->and($history->confirmed_at)->toBeNull()
        ->and($f['event']->load(['snapshotManualGrant', 'bonusDay'])->snapshotManualGrant)->toBeNull()
        ->and($f['event']->bonusDay)->toBeNull()->and($f['event']->is_first_qualifying_completion)->toBeNull()
        ->and($f['event']->calculated_suns)->toBeNull()->and($f['event']->member_status_snapshot)->toBeNull()
        ->and($f['customer']->authAccount)->toBeNull();
    $g = m3Fixture(false, ['is_first_qualifying_completion' => false, 'bonus_day_outcome' => 'NotFirst']);
    expect($g['event']->is_first_qualifying_completion)->toBeFalse()->and($g['event']->toArray()['is_first_qualifying_completion'])->toBeFalse();
});

it('rejects cross-owner participant and grant associations without composite model hooks', function () {
    $f = m3Fixture();
    $g = m3Fixture();
    $ids = array_map(fn ($model) => $model->id, $f);
    foreach (['participant', 'snapshotManualGrant'] as $relation) {
        $event = new ReferralRewardEvent;
        $referrer = $relation === 'participant' ? $f['referrer'] : $g['referrer'];
        $values = batch5Event($ids, ['referrer_customer_id_snapshot' => $referrer->id,
            'qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $f['grant']->id]);
        foreach ($values as $field => $value) {
            $event->$field = $value;
        }
        $event->$relation()->associate($relation === 'participant' ? $g['participant'] : $f['grant']);
        expect($event->referred_customer_id_snapshot)->toBe($f['customer']->id)
            ->and($event->referrer_customer_id_snapshot)->toBe($referrer->id);
        batch4Rejects(fn () => $event->save(), '23503');
    }
});

it('preserves supplied UUIDs and separates factual dates from late processing and history instants', function () {
    $f = m3Fixture(true, ['eligibility_snapshot_at' => CarbonImmutable::parse('2026-09-30T12:00:00.123456+13:00')->utc()], true);
    foreach (['root', 'history', 'event', 'bonus'] as $key) {
        expect(Str::isUuid($f[$key]->id, 7))->toBeTrue();
    }
    expect($f['event']->toArray()['event_business_date'])->toBe('2026-09-27')
        ->and($f['event']->toArray()['eligibility_snapshot_at'])->toBe('2026-09-29T23:00:00.123456Z')
        ->and($f['bonus']->toArray()['effective_date'])->toBe('2026-09-27')
        ->and($f['history']->toArray()['effective_from'])->toBe('2026-09-01T00:00:00.000000Z')
        ->and($f['history']->toArray()['confirmed_at'])->toBe('2026-09-02T00:00:00.000000Z');
    $fact = $f['participant']->travelDayFacts()->where('travel_date', '2026-09-27')->firstOrFail();
    $fact->validity_status = ValidityStatus::Invalid;
    $fact->correction_reference = 'later:review';
    m1AuditedSave($fact, $f['operator']);
    $f['event']->processing_status = ProcessingStatus::NeedsReview;
    $f['event']->last_error = 'Original travel corrected; explicit review required';
    $f['event']->save();
    expect($f['event']->refresh()->toArray()['event_business_date'])->toBe('2026-09-27')
        ->and($f['bonus']->refresh()->toArray()['effective_date'])->toBe('2026-09-27')
        ->and($f['bonus']->validity_status)->toBe(ValidityStatus::Valid);
});

it('filters only the eight approved stable referral predicates', function () {
    $a = m3Fixture();
    $b = m3Fixture();
    $b['event']->processing_status = ProcessingStatus::NeedsReview;
    $b['event']->save();
    $b['bonus']->validity_status = ValidityStatus::Invalid;
    m1AuditedSave($b['bonus'], $b['operator']);
    expect(ReferralRelationship::forReferredCustomer($a['customer']->id)->pluck('id')->all())->toBe([$a['root']->id])
        ->and(ReferralRelationshipHistory::confirmed()->forRelationship($a['root']->id)->pluck('id')->all())->toBe([$a['history']->id])
        ->and(ReferralRelationshipHistory::forRelationship($b['root']->id)->orderBy('version')->pluck('id')->all())->toBe([$b['initialHistory']->id, $b['history']->id])
        ->and(ReferralRewardEvent::pending()->pluck('id')->all())->toBe([$a['event']->id])
        ->and(ReferralRewardEvent::needingReview()->pluck('id')->all())->toBe([$b['event']->id])
        ->and(ReferralRewardEvent::forParticipant($a['participant']->id)->pluck('id')->all())->toBe([$a['event']->id])
        ->and(ReferralBonusDay::valid()->pluck('id')->all())->toBe([$a['bonus']->id])
        ->and(ReferralBonusDay::forBeneficiary($b['referrer']->id)->pluck('id')->all())->toBe([$b['bonus']->id]);
    $b['event']->processing_status = ProcessingStatus::Failed;
    $b['event']->save();
    expect(ReferralRewardEvent::needingReview()->count())->toBe(0)->and(ReferralRewardEvent::pending()->count())->toBe(1);
});

it('keeps root and history append-only and event snapshots protected while allowing explicit processing and audited bonus correction', function () {
    $f = m3Fixture();
    foreach (['root' => 'referred_customer_id', 'history' => 'new_referrer_customer_id'] as $key => $field) {
        $f[$key]->$field = $f['oldReferrer']->id;
        batch4Rejects(fn () => $f[$key]->save(), '42501');
        batch4Rejects(fn () => $f[$key]->delete(), '42501');
    }
    $f['event']->event_business_date = '2026-09-30';
    batch4Rejects(fn () => $f['event']->save(), '42501');
    $f['event']->refresh()->reward_rate = 999;
    batch4Rejects(fn () => $f['event']->save());
    $f['event']->refresh()->processing_status = ProcessingStatus::Processing;
    $f['event']->save();
    expect($f['event']->refresh()->processing_status)->toBe(ProcessingStatus::Processing);
    $f['bonus']->effective_date = '2026-09-30';
    batch4Rejects(fn () => $f['bonus']->save(), '42501');
    $f['bonus']->refresh()->validity_status = ValidityStatus::Invalid;
    batch4Rejects(fn () => $f['bonus']->save());
    $f['bonus']->refresh()->validity_status = ValidityStatus::Invalid;
    m1AuditedSave($f['bonus'], $f['operator']);
    expect($f['bonus']->refresh()->validity_status)->toBe(ValidityStatus::Invalid);
    batch4Rejects(fn () => $f['event']->delete(), '42501');
    batch4Rejects(fn () => $f['bonus']->delete(), '42501');
});

it('does not equate a successful Eloquent save with deferred reward output completion', function () {
    $f = m3Fixture();
    $saved = false;
    try {
        DB::transaction(function () use ($f, &$saved) {
            $f['event']->processing_status = ProcessingStatus::Succeeded;
            $f['event']->settled_at = '2026-10-01';
            $saved = $f['event']->save();
        });
        $this->fail('Incomplete referral output committed.');
    } catch (PDOException $exception) {
        expect($exception->errorInfo[0])->toBe('23514');
    }
    expect($saved)->toBeTrue()->and($f['event']->refresh()->processing_status)->toBe(ProcessingStatus::Pending)
        ->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('resolves an explicit no-award decision without consulting feature flags or issuing outputs', function () {
    $f = m3Fixture(false, ['first_qualifying_state_snapshot' => 'Unknown', 'is_first_qualifying_completion' => null,
        'first_completion_source_snapshot' => null, 'reward_rate' => null, 'calculated_suns' => null,
        'eligibility_outcome' => 'PendingDecision', 'bonus_day_outcome' => 'PendingDecision']);
    $before = $f['referrer']->refresh()->getRawOriginal();
    $event = $f['event'];
    $event->eligibility_outcome = EligibilityOutcome::Ineligible;
    $event->bonus_day_outcome = BonusDayOutcome::Ineligible;
    $event->calculated_suns = 0;
    $event->outcome_reason = 'Explicit test no-award decision';
    $event->processing_status = ProcessingStatus::Succeeded;
    $event->settled_at = '2026-10-01 01:02:03.123456';
    $event->save();
    expect($event->refresh()->is_first_qualifying_completion)->toBeNull()
        ->and($event->calculated_suns)->toBe(0)->and($event->reward_rate)->toBeNull()
        ->and($event->toArray()['settled_at'])->toBe('2026-10-01T01:02:03.123456Z')
        ->and($f['referrer']->refresh()->getRawOriginal())->toBe($before)
        ->and(DB::table('system_settings')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(ReferralBonusDay::count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
    foreach ([ReferralRelationship::class, ReferralRelationshipHistory::class, ReferralRewardEvent::class, ReferralBonusDay::class] as $class) {
        foreach (['isRewardEnabled', 'shouldIssueReferralReward', 'calculateRewardRate', 'currentMembership', 'ancestors', 'descendants', 'issueSuns', 'rewardTransaction'] as $method) {
            expect(method_exists($class, $method))->toBeFalse();
        }
    }
});

it('matches each new referral enum vocabulary to its PostgreSQL CHECK', function () {
    foreach ([
        [ReferralRelationshipStatus::class, 'ck_referral_relationship_history_status'],
        [ReferralSourceType::class, 'ck_referral_relationship_history_source_type'],
        [BonusDayOutcome::class, 'ck_referral_reward_events_bonus_outcome'],
        [ProcessingStatus::class, 'ck_referral_reward_events_processing'],
    ] as [$enum, $constraint]) {
        $definition = DB::selectOne('SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conname = ?', [$constraint])->definition;
        preg_match_all("/'([^']+)'::text/", $definition, $values);
        expect($values[1])->toBe(array_map(fn ($case) => $case->value, $enum::cases()));
    }
});
