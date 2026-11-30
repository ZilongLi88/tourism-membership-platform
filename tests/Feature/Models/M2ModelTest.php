<?php

use App\Enums\MembershipChangeType;
use App\Enums\MembershipLevel;
use App\Enums\TravelSourceType;
use App\Enums\ValidityStatus;
use App\Models\Customer;
use App\Models\ManualVipGrant;
use App\Models\MembershipHistory;
use App\Models\TravelDayFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('models', 'm2');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('M2 requires the isolated PostgreSQL database and schema owner.');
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

function m2Fixture(): array
{
    $f = m1FixtureWithoutSetting();
    $ids = array_map(fn ($model) => $model->getKey(), $f);
    $f['grant'] = m1Save(ManualVipGrant::class, [
        'customer_id' => $ids['customer'], 'granted_by' => $ids['operator'],
        'granted_at' => '2026-09-11 13:00:00.123456', 'effective_from' => '2026-09-12 12:00:00',
        'expires_at' => '2027-09-12 12:00:00', 'reason' => 'Explicit test authorization', 'source_key' => (string) Str::uuid(),
    ]);
    $f['fact'] = m1Save(TravelDayFact::class, batch4Fact($ids));
    $f['history'] = m1Save(MembershipHistory::class, batch4History($ids, [
        'qualification_source' => 'manual_grant', 'manual_grant_id' => $f['grant']->id, 'changed_by' => $ids['operator'],
    ]));

    return $f;
}

it('persists the exact M2 mapping with guarded UUIDs and no automatic timestamps', function (string $key, string $class, string $table) {
    $model = m2Fixture()[$key];
    expect($model)->toBeInstanceOf($class)->not->toBeInstanceOf(Pivot::class);
    expect($model->getTable())->toBe($table)->and($model->getKeyName())->toBe('id')
        ->and($model->getKeyType())->toBe('string')->and($model->getIncrementing())->toBeFalse()
        ->and(Str::isUuid($model->getKey(), 4))->toBeTrue()->and($model->usesTimestamps())->toBeFalse()
        ->and($model->getCreatedAtColumn())->toBeNull()->and($model->getUpdatedAtColumn())->toBeNull()
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')->and($model->getGuarded())->toBe(['*'])
        ->and($model->getFillable())->toBe([])->and($model->getTouchedRelations())->toBe([])
        ->and($model->getConnectionName())->toBe('pgsql_runtime')->and((new $class)->getConnectionName())->toBeNull();
    expect(fn () => $model->fill(['customer_id' => (string) Str::uuid()]))->toThrow(MassAssignmentException::class);
    expect($model->getAttributes())->not->toHaveKey('updated_at');
    if ($key === 'fact') {
        expect($model->created_at)->toBeInstanceOf(CarbonImmutable::class);
    } elseif ($key === 'history') {
        expect($model->recorded_at)->toBeInstanceOf(CarbonImmutable::class);
    } else {
        expect($model->getAttributes())->not->toHaveKey('created_at');
    }
    $before = $model->getRawOriginal();
    $model->save();
    expect($model->refresh()->getRawOriginal())->toBe($before);
})->with([
    ['grant', ManualVipGrant::class, 'manual_vip_grants'],
    ['fact', TravelDayFact::class, 'travel_day_facts'],
    ['history', MembershipHistory::class, 'membership_history'],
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
})->with([ManualVipGrant::class, TravelDayFact::class, MembershipHistory::class]);

it('loads every M2 relationship and inverse across two independent owner graphs', function () {
    $graphs = [m2Fixture(), m2Fixture()];
    foreach ($graphs as $f) {
        $p = $f['participant'];
        foreach (['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP',
            'membership_snapshot_at' => '2026-09-28', 'snapshot_qualification_source' => 'manual_grant', 'snapshot_manual_grant_id' => $f['grant']->id] as $key => $value) {
            $p->$key = $value;
        }
        $p->save();
        $g = $f['grant'];
        $g->revoked_at = '2026-10-01';
        $g->revoked_by = $f['operator']->id;
        $g->revocation_reason = 'Explicit test revocation';
        $g->save();
    }
    $edges = [
        ['grant', 'customer', 'customer', 'manualVipGrants'],
        ['grant', 'grantedBy', 'operator', 'grantedVipGrants'],
        ['grant', 'revokedBy', 'operator', 'revokedVipGrants'],
        ['fact', 'customer', 'customer', 'travelDayFacts'],
        ['fact', 'participant', 'participant', 'travelDayFacts'],
        ['fact', 'verifiedBy', 'operator', 'verifiedTravelDayFacts'],
        ['history', 'customer', 'customer', 'membershipHistory'],
        ['history', 'manualGrant', 'grant', 'membershipHistory'],
        ['history', 'changedBy', 'operator', 'membershipChanges'],
        ['participant', 'snapshotManualGrant', 'grant', 'participantSnapshots'],
    ];
    foreach ($edges as [$source, $forward, $target, $inverse]) {
        $children = $graphs[0][$source]::with($forward)->findMany(array_map(fn ($f) => $f[$source]->id, $graphs))->keyBy('id');
        $parents = $graphs[0][$target]::with($inverse)->findMany(array_map(fn ($f) => $f[$target]->id, $graphs))->keyBy('id');
        foreach ($graphs as $f) {
            expect($children[$f[$source]->id]->$forward->id)->toBe($f[$target]->id)
                ->and($parents[$f[$target]->id]->$inverse->modelKeys())->toBe([$f[$source]->id])
                ->and($f[$source]->fresh()->$forward->id)->toBe($f[$target]->id);
        }
    }
    expect($graphs[0]['fact']->fresh()->participant->booking->departure->tour->id)->toBe($graphs[0]['tour']->id);
});

it('preserves unlinked historical facts and nullable system decisions without synthetic owners', function () {
    $f = m2Fixture();
    $ids = array_map(fn ($model) => $model->id, $f);
    $fact = m1Save(TravelDayFact::class, batch4Fact($ids, ['participant_id' => null, 'source_type' => 'historical_import',
        'imported_at' => '2026-09-30', 'evidence_note' => 'Original historical evidence']));
    $history = m1Save(MembershipHistory::class, ['customer_id' => $f['customer']->id, 'change_type' => 'registration_status',
        'new_member_status' => 'Active', 'effective_at' => '2026-09-28', 'reason' => 'System evidence', 'operation_key' => (string) Str::uuid()]);
    expect($fact->load('participant')->participant)->toBeNull()->and($fact->customer->authAccount)->toBeNull()
        ->and($history->load(['manualGrant', 'changedBy'])->manualGrant)->toBeNull()->and($history->changedBy)->toBeNull()
        ->and($history->qualifying_days)->toBeNull()->and($history->evaluated_on)->toBeNull()
        ->and($f['grant']->revokedBy)->toBeNull()->and($f['participant']->snapshotManualGrant)->toBeNull();
    expect($f['customer']->travelDayFacts()->count())->toBe(2);
});

it('leaves companion ownership enforcement to PostgreSQL after an Eloquent association', function () {
    $f = m2Fixture();
    $other = m0Customer();
    $fact = new TravelDayFact;
    foreach (batch4Fact(['customer' => $other->id, 'participant' => null, 'operator' => $f['operator']->id], ['travel_date' => '2026-09-26']) as $key => $value) {
        $fact->$key = $value;
    }
    $fact->participant()->associate($f['participant']);
    expect($fact->customer_id)->toBe($other->id)->and($fact->participant_id)->toBe($f['participant']->id);
    batch4Rejects(fn () => $fact->save(), '23503');
    $history = new MembershipHistory;
    foreach (batch4History(['customer' => $other->id], ['qualification_source' => 'manual_grant']) as $key => $value) {
        $history->$key = $value;
    }
    $history->manualGrant()->associate($f['grant']);
    expect($history->customer_id)->toBe($other->id);
    batch4Rejects(fn () => $history->save(), '23503');
});

it('preserves Auckland boundaries and distinct business and observation dates without automatic expiry', function () {
    $f = m2Fixture();
    $grant = m1Save(ManualVipGrant::class, ['id' => (string) Str::uuid7(), 'customer_id' => $f['customer']->id,
        'granted_by' => $f['operator']->id, 'source_key' => (string) Str::uuid(), 'reason' => 'DST interval evidence',
        'effective_from' => CarbonImmutable::parse('2026-09-27 00:00:00', 'Pacific/Auckland')->utc(),
        'expires_at' => CarbonImmutable::parse('2027-09-27 00:00:00', 'Pacific/Auckland')->utc(),
        'granted_at' => CarbonImmutable::parse('2026-09-27T12:00:00.123456+13:00')->utc()]);
    expect(Str::isUuid($grant->id, 7))->toBeTrue()->and($grant->effective_from->format('Y-m-d H:i:s'))->toBe('2026-09-26 12:00:00')
        ->and($grant->expires_at->format('Y-m-d H:i:s'))->toBe('2027-09-26 11:00:00')
        ->and($grant->granted_at->format('Y-m-d H:i:s.u'))->toBe('2026-09-26 23:00:00.123456');
    $fact = m1Save(TravelDayFact::class, batch4Fact(['customer' => $f['customer']->id, 'participant' => null, 'operator' => $f['operator']->id],
        ['id' => (string) Str::uuid7(), 'travel_date' => '2024-02-29', 'source_type' => 'historical_import', 'evidence_note' => 'Date-only original record',
            'verified_at' => '2026-09-28 01:02:03.123456', 'imported_at' => '2026-09-30 01:02:03.654321']));
    expect(Str::isUuid($fact->id, 7))->toBeTrue()->and($fact->toArray()['travel_date'])->toBe('2024-02-29')
        ->and($fact->toArray()['verified_at'])->toBe('2026-09-28T01:02:03.123456Z')
        ->and($fact->toArray()['imported_at'])->toBe('2026-09-30T01:02:03.654321Z');
    $history = m1Save(MembershipHistory::class, batch4History(['customer' => $f['customer']->id],
        ['id' => (string) Str::uuid7(), 'effective_at' => '2026-09-27 11:00:00', 'evaluated_at' => '2026-09-28 01:02:03.123456', 'recorded_at' => '2026-10-01 01:02:03.654321']));
    expect(Str::isUuid($history->id, 7))->toBeTrue()->and($history->toArray()['evaluated_on'])->toBe('2026-09-28')
        ->and($history->toArray()['effective_at'])->toBe('2026-09-27T11:00:00.000000Z')
        ->and($history->toArray()['evaluated_at'])->toBe('2026-09-28T01:02:03.123456Z')
        ->and($history->toArray()['recorded_at'])->toBe('2026-10-01T01:02:03.654321Z');
});

it('uses only the eight approved stable scopes with independent counterexamples', function () {
    $a = m2Fixture();
    $b = m2Fixture();
    $b['grant']->revoked_at = '2026-10-01';
    $b['grant']->revoked_by = $b['operator']->id;
    $b['grant']->revocation_reason = 'Test revocation';
    $b['grant']->save();
    $b['fact']->validity_status = ValidityStatus::Invalid;
    $b['fact']->correction_reference = 'test:review';
    m1AuditedSave($b['fact'], $b['operator']);
    $import = m1Save(TravelDayFact::class, batch4Fact(['customer' => $a['customer']->id, 'participant' => null, 'operator' => $a['operator']->id],
        ['source_type' => 'historical_import', 'imported_at' => '2026-09-30', 'evidence_note' => 'Original source']));
    $registration = m1Save(MembershipHistory::class, ['customer_id' => $a['customer']->id, 'change_type' => 'registration_status',
        'new_member_status' => 'Active', 'effective_at' => '2026-09-28', 'reason' => 'Evidence', 'operation_key' => 'registration']);
    expect(ManualVipGrant::unrevoked()->pluck('id')->all())->toBe([$a['grant']->id])
        ->and(ManualVipGrant::forCustomer($b['customer']->id)->pluck('id')->all())->toBe([$b['grant']->id])
        ->and(TravelDayFact::valid()->ofSource(TravelSourceType::SystemTrip)->pluck('id')->all())->toBe([$a['fact']->id])
        ->and(TravelDayFact::forCustomer($b['customer']->id)->pluck('id')->all())->toBe([$b['fact']->id])
        ->and(TravelDayFact::ofSource(TravelSourceType::HistoricalImport)->pluck('id')->all())->toBe([$import->id])
        ->and(MembershipHistory::forCustomer($b['customer']->id)->pluck('id')->all())->toBe([$b['history']->id])
        ->and(MembershipHistory::forOperation('registration')->pluck('id')->all())->toBe([$registration->id])
        ->and(MembershipHistory::ofChangeType(MembershipChangeType::Level)->forCustomer($a['customer']->id)->pluck('id')->all())->toBe([$a['history']->id]);
    $this->travelTo(CarbonImmutable::parse('2030-01-01'));
    expect(ManualVipGrant::unrevoked()->pluck('id')->all())->toBe([$a['grant']->id]);
    $this->travelBack();
});

it('retains PostgreSQL mutation protection while allowing explicit canonical audited corrections and revocation', function () {
    $f = m2Fixture();
    $f['history']->reason = 'Silent rewrite';
    batch4Rejects(fn () => $f['history']->save(), '42501');
    batch4Rejects(fn () => $f['history']->delete(), '42501');
    $f['grant']->reason = 'Silent authorization rewrite';
    batch4Rejects(fn () => $f['grant']->save(), '42501');
    batch4Rejects(fn () => $f['grant']->delete(), '42501');
    $fact = $f['fact'];
    $original = $fact->getRawOriginal();
    $fact->travel_date = '2026-09-26';
    $fact->correction_reference = 'verified:correction';
    batch4Rejects(fn () => $fact->save());
    $fact->refresh();
    $fact->travel_date = '2026-09-26';
    $fact->correction_reference = 'verified:correction';
    m1AuditedSave($fact, $f['operator']);
    expect($fact->refresh()->toArray()['travel_date'])->toBe('2026-09-26')
        ->and($fact->source_key)->toBe($original['source_key'])->and($fact->getRawOriginal('created_at'))->toBe($original['created_at']);
    batch4Rejects(fn () => $fact->delete(), '42501');
    $grant = $f['grant']->refresh();
    $grant->revoked_at = '2026-10-01';
    $grant->revoked_by = $f['operator']->id;
    $grant->revocation_reason = 'Explicit authorization evidence';
    $grant->save();
    expect($grant->refresh()->revokedBy->id)->toBe($f['operator']->id)
        ->and($f['history']->refresh()->manualGrant->id)->toBe($grant->id);
});

it('persists evidence without qualification aggregation transitions or reward side effects', function () {
    $f = m2Fixture();
    $customer = $f['customer']->refresh()->getRawOriginal();
    $ids = array_map(fn ($model) => $model->id, $f);
    for ($i = 0; $i < 2; $i++) {
        m1Save(TravelDayFact::class, batch4Fact($ids, ['participant_id' => null, 'source_type' => 'manual_verified_history', 'evidence_note' => 'Independent source']));
    }
    expect(TravelDayFact::valid()->forCustomer($f['customer']->id)->count())->toBe(3)
        ->and($f['history']->qualifying_days)->toBe(12)->and($f['history']->new_level)->toBe(MembershipLevel::VIP)
        ->and($f['customer']->refresh()->getRawOriginal())->toBe($customer)
        ->and(MembershipHistory::count())->toBe(1)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('referral_bonus_days')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
    foreach ([ManualVipGrant::class, TravelDayFact::class, MembershipHistory::class, Customer::class] as $class) {
        foreach (['scopeCurrentVip', 'scopeQualifying', 'scopeEffective', 'getIsVipAttribute', 'calculateMembership', 'issueRewards'] as $method) {
            expect(method_exists($class, $method))->toBeFalse();
        }
    }
});

it('keeps the new enum vocabularies identical to the existing PostgreSQL checks', function () {
    foreach ([
        [TravelSourceType::class, 'ck_travel_day_facts_source_type'],
        [ValidityStatus::class, 'ck_travel_day_facts_validity'],
        [MembershipChangeType::class, 'ck_membership_history_change_type'],
    ] as [$enum, $constraint]) {
        $definition = DB::selectOne('SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conname = ?', [$constraint])->definition;
        preg_match_all("/'([^']+)'::text/", $definition, $values);
        expect($values[1])->toBe(array_map(fn ($case) => $case->value, $enum::cases()));
    }
});
