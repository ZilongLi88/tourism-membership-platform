<?php

use App\Enums\ActivityPublicationStatus;
use App\Enums\ActivityRegistrationStatus;
use App\Enums\MembershipLevel;
use App\Enums\NotificationDeliveryStatus;
use App\Models\AuthAccount;
use App\Models\BookingParticipant;
use App\Models\Customer;
use App\Models\ManualVipGrant;
use App\Models\NotificationRecord;
use App\Models\Operator;
use App\Models\SunTransaction;
use App\Models\SystemSetting;
use App\Models\VipActivity;
use App\Models\VipActivityRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses()->group('models', 'm5');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('M5 requires the isolated PostgreSQL database and schema owner.');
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

function m5Fixture(bool $suppliedIds = false): array
{
    $f = ['customer' => m0Customer(), 'operator' => m0Operator()];
    $id = fn () => $suppliedIds ? ['id' => (string) Str::uuid7()] : [];
    $f['grant'] = m1Save(ManualVipGrant::class, ['customer_id' => $f['customer']->id, 'granted_by' => $f['operator']->id,
        'granted_at' => '2026-09-12 13:00:00', 'effective_from' => '2026-09-12 12:00:00', 'expires_at' => '2027-09-12 12:00:00',
        'reason' => 'Explicit test grant', 'source_key' => (string) Str::uuid()]);
    $f['activity'] = m1Save(VipActivity::class, batch7Activity(m4Ids($f)) + $id());
    $f['registration'] = m1Save(VipActivityRegistration::class, batch7Registration(m4Ids($f), [
        'qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $f['grant']->id, 'qualifying_days_snapshot' => null,
    ]) + $id());
    $f['notification'] = m1Save(NotificationRecord::class, batch7Notification(m4Ids($f), [
        'source_id' => $f['registration']->id, 'payload' => (object) ['message' => 'Explicit event', 'amount' => '1.01'],
    ]) + $id());

    return $f;
}

it('maps the M5 records with guarded UUIDs and exact housekeeping timestamp modes', function (string $key, string $class, string $table, bool $timestamps) {
    $model = m5Fixture()[$key];
    expect($model)->toBeInstanceOf($class)->not->toBeInstanceOf(Pivot::class);
    expect($model->getTable())->toBe($table)->and($model->getKeyName())->toBe('id')
        ->and($model->getKeyType())->toBe('string')->and($model->getIncrementing())->toBeFalse()
        ->and(Str::isUuid($model->id, 4))->toBeTrue()->and($model->usesTimestamps())->toBe($timestamps)
        ->and($model->getCreatedAtColumn())->toBe($timestamps ? 'created_at' : null)
        ->and($model->getUpdatedAtColumn())->toBe($timestamps ? 'updated_at' : null)
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')->and($model->getGuarded())->toBe(['*'])
        ->and($model->getFillable())->toBe([])->and($model->getTouchedRelations())->toBe([])
        ->and($model->getConnectionName())->toBe('pgsql_runtime')->and((new $class)->getConnectionName())->toBeNull();
    expect(fn () => $model->fill(['id' => (string) Str::uuid()]))->toThrow(MassAssignmentException::class);
    expect($model->created_at)->toBeInstanceOf(CarbonImmutable::class);
    if ($timestamps) {
        expect($model->updated_at)->toBeInstanceOf(CarbonImmutable::class);
    } else {
        expect($model->getAttributes())->not->toHaveKey('updated_at');
        expect($model->attempt_count)->toBe(0);
    }
    $before = $model->getRawOriginal();
    $model->save();
    expect($model->refresh()->getRawOriginal())->toBe($before);
})->with([
    ['activity', VipActivity::class, 'vip_activities', true],
    ['registration', VipActivityRegistration::class, 'vip_activity_registrations', true],
    ['notification', NotificationRecord::class, 'notifications', false],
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
})->with([VipActivity::class, VipActivityRegistration::class, NotificationRecord::class]);

it('loads all M5 relationships and inverses across two owner graphs', function () {
    $graphs = [m5Fixture(), m5Fixture()];
    foreach ([['activity', 'createdBy', 'operator', 'createdActivities'],
        ['registration', 'activity', 'activity', 'registrations'], ['registration', 'customer', 'customer', 'activityRegistrations'],
        ['registration', 'snapshotManualGrant', 'grant', 'activityRegistrationSnapshots'],
        ['notification', 'recipient', 'customer', 'notificationRecords']] as [$source, $forward, $target, $inverse]) {
        $children = $graphs[0][$source]::with($forward)->findMany(array_map(fn ($f) => $f[$source]->id, $graphs))->keyBy('id');
        $parents = $graphs[0][$target]::with($inverse)->findMany(array_map(fn ($f) => $f[$target]->id, $graphs))->keyBy('id');
        foreach ($graphs as $f) {
            expect($children[$f[$source]->id]->$forward->id)->toBe($f[$target]->id)
                ->and($parents[$f[$target]->id]->$inverse->modelKeys())->toBe([$f[$source]->id])
                ->and($f[$source]->fresh()->$forward->id)->toBe($f[$target]->id);
        }
    }
});

it('preserves nullable pending evidence and enforces grant ownership after association', function () {
    $f = m5Fixture();
    $other = m0Customer();
    $pending = m1Save(VipActivityRegistration::class, ['activity_id' => $f['activity']->id, 'customer_id' => $other->id,
        'registration_status' => 'Pending', 'registered_at' => '2026-09-14']);
    expect($pending->snapshotManualGrant)->toBeNull()->and($pending->membership_level_snapshot)->toBeNull()
        ->and($pending->confirmed_at)->toBeNull()->and($pending->qualifying_days_snapshot)->toBeNull()
        ->and($f['activity']->ends_at)->toBeNull()->and($f['notification']->read_at)->toBeNull();
    $pending->snapshotManualGrant()->associate($f['grant']);
    expect($pending->customer_id)->toBe($other->id);
    batch4Rejects(fn () => $pending->save(), '23503');
});

it('permits initial confirmation but preserves captured eligibility after revocation expiry and cancellation', function () {
    $f = m5Fixture();
    $other = m0Customer();
    $pending = m1Save(VipActivityRegistration::class, ['activity_id' => $f['activity']->id, 'customer_id' => $other->id,
        'registration_status' => 'Pending', 'registered_at' => '2026-09-14']);
    foreach (batch7Registration(['activity' => $f['activity']->id, 'customer' => $other->id]) as $key => $value) {
        $pending->$key = $value;
    }
    $pending->save();
    expect($pending->refresh()->membership_level_snapshot)->toBe(MembershipLevel::VIP);
    $registration = $f['registration'];
    $snapshot = $registration->getRawOriginal();
    $f['grant']->revoked_at = '2026-10-01';
    $f['grant']->revoked_by = $f['operator']->id;
    $f['grant']->revocation_reason = 'Explicit later revocation';
    $f['grant']->save();
    $this->travelTo(CarbonImmutable::parse('2030-01-01'));
    $registration->registration_status = ActivityRegistrationStatus::Cancelled;
    $registration->save();
    $this->travelBack();
    foreach (['confirmed_at', 'membership_level_snapshot', 'qualification_source_snapshot', 'manual_grant_id_snapshot', 'qualifying_days_snapshot', 'qualification_rule_version', 'confirmation_operation_key'] as $field) {
        expect($registration->refresh()->getRawOriginal($field))->toBe($snapshot[$field]);
    }
    $registration->membership_level_snapshot = MembershipLevel::Normal;
    batch4Rejects(fn () => $registration->save());
    batch4Rejects(fn () => $registration->delete(), '42501');
});

it('preserves UUIDs and immutable UTC microseconds without touching parent timestamps', function () {
    $f = m5Fixture(true);
    foreach (['activity', 'registration', 'notification'] as $key) {
        expect(Str::isUuid($f[$key]->id, 7))->toBeTrue();
    }
    $activity = $f['activity'];
    $activity->starts_at = CarbonImmutable::parse('2026-10-01T19:00:00.123456+13:00')->utc();
    $activity->save();
    expect($activity->refresh()->toArray()['starts_at'])->toBe('2026-10-01T06:00:00.123456Z');
    $parentTime = $activity->getRawOriginal('updated_at');
    $registration = $f['registration'];
    $oldTime = $registration->updated_at;
    $this->travelTo($oldTime->addDay());
    $registration->registration_status = ActivityRegistrationStatus::Cancelled;
    $registration->save();
    $this->travelBack();
    expect($registration->refresh()->updated_at->greaterThan($oldTime))->toBeTrue()
        ->and($activity->refresh()->getRawOriginal('updated_at'))->toBe($parentTime);
    $f['notification']->read_at = CarbonImmutable::parse('2026-10-02T12:00:00.654321+13:00')->utc();
    $f['notification']->save();
    expect($f['notification']->refresh()->toArray()['read_at'])->toBe('2026-10-01T23:00:00.654321Z');
});

it('preserves object payloads and immutable outbox provenance while mapping explicit delivery and read metadata', function () {
    $f = m5Fixture();
    $n = m1Save(NotificationRecord::class, batch7Notification(m4Ids($f), ['payload' => (object) []]));
    expect($n->payload)->toBeInstanceOf(stdClass::class)->and(json_encode($n->payload))->toBe('{}');
    $n->payload = (object) ['message' => 'Silent rewrite'];
    batch4Rejects(fn () => $n->save(), '42501');
    $n->refresh();
    $n->source_id = (string) Str::uuid();
    batch4Rejects(fn () => $n->save(), '42501');
    batch4Rejects(fn () => $n->delete(), '42501');
    $n->refresh();
    $n->read_at = '2026-09-15 00:01:00.123456';
    $n->save();
    expect($n->refresh()->delivery_status)->toBe(NotificationDeliveryStatus::Pending)->and($n->attempt_count)->toBe(0);
    foreach (['delivery_status' => 'Processing', 'locked_at' => '2026-09-15 00:00:00', 'lease_expires_at' => '2026-09-15 00:05:00',
        'claim_token' => (string) Str::uuid(), 'attempt_count' => 1] as $key => $value) {
        $n->$key = $value;
    }
    $n->save();
    expect($n->refresh()->claim_token)->toBeString()->and($n->lease_expires_at)->toBeInstanceOf(CarbonImmutable::class);
    // Test representation only: future dispatchers must use token-conditional acknowledgement transactions.
    foreach (batch7Acknowledgement() as $key => $value) {
        $n->$key = $value;
    }
    $n->save();
    expect($n->refresh()->delivery_status)->toBe(NotificationDeliveryStatus::Delivered)->and($n->claim_token)->toBeNull()
        ->and($n->attempt_count)->toBe(1)->and($n->toArray()['read_at'])->toBe('2026-09-15T00:01:00.123456Z')
        ->and(json_encode($n->payload))->toBe('{}');
});

it('filters exactly the approved activity and outbox scopes using a supplied lease instant', function () {
    $a = m5Fixture();
    $b = m5Fixture();
    $b['activity']->publication_status = ActivityPublicationStatus::Draft;
    $b['activity']->save();
    $b['registration']->registration_status = ActivityRegistrationStatus::Cancelled;
    $b['registration']->save();
    $b['notification']->delivery_status = NotificationDeliveryStatus::Failed;
    $b['notification']->last_error = 'Test delivery failure';
    $b['notification']->read_at = '2026-09-15';
    $b['notification']->save();
    $processing = [];
    foreach (['2026-09-15 00:05:00.123455', '2026-09-15 00:05:00.123456', '2026-09-15 00:05:00.123457'] as $expires) {
        $processing[] = m1Save(NotificationRecord::class, batch7Notification(m4Ids($a), ['payload' => (object) [],
            'delivery_status' => 'Processing', 'locked_at' => '2026-09-15', 'lease_expires_at' => $expires, 'claim_token' => (string) Str::uuid(), 'attempt_count' => 1]));
    }
    $delivered = m1Save(NotificationRecord::class, batch7Notification(m4Ids($a), ['payload' => (object) [], 'delivery_status' => 'Delivered', 'delivered_at' => '2026-09-15']));
    expect(VipActivity::published()->pluck('id')->all())->toBe([$a['activity']->id])
        ->and(VipActivityRegistration::confirmed()->pluck('id')->all())->toBe([$a['registration']->id])
        ->and(VipActivityRegistration::forActivity($b['activity']->id)->pluck('id')->all())->toBe([$b['registration']->id])
        ->and(VipActivityRegistration::forCustomer($a['customer']->id)->pluck('id')->all())->toBe([$a['registration']->id])
        ->and(NotificationRecord::pendingDelivery()->pluck('id')->all())->toBe([$a['notification']->id])
        ->and(NotificationRecord::deliveryCandidates()->pluck('id')->all())->toEqualCanonicalizing([$a['notification']->id, $b['notification']->id])
        ->and(NotificationRecord::unread()->pluck('id')->all())->toEqualCanonicalizing([$a['notification']->id, ...array_map(fn ($n) => $n->id, $processing), $delivered->id])
        ->and(NotificationRecord::expiredLeases(CarbonImmutable::parse('2026-09-15T12:05:00.123456+12:00'))->pluck('id')->all())->toEqualCanonicalizing([$processing[0]->id, $processing[1]->id]);
    expect($processing[0]->refresh()->attempt_count)->toBe(1);
});

it('does not calculate capacity eligibility or dispatch delivery when persistence changes', function () {
    Queue::fake();
    Mail::fake();
    Http::preventStrayRequests();
    $f = m5Fixture();
    $other = m0Customer();
    m1Save(VipActivityRegistration::class, batch7Registration(['activity' => $f['activity']->id, 'customer' => $other->id]));
    expect($f['activity']->capacity)->toBe(1)->and($f['activity']->registrations()->confirmed()->count())->toBe(2)
        ->and($other->member_status)->toBeNull()->and($other->authAccount)->toBeNull()
        ->and(NotificationRecord::count())->toBe(1)->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0)
        ->and(DB::table('sun_transactions')->count())->toBe(0);
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
    Http::assertNothingSent();
    foreach ([VipActivity::class, VipActivityRegistration::class, NotificationRecord::class] as $class) {
        foreach (['currentEligibility', 'reserveCapacity', 'registerCustomer', 'send', 'dispatch', 'claim', 'acknowledge', 'scheduleRetry', 'scanOutbox'] as $method) {
            expect(method_exists($class, $method))->toBeFalse();
        }
    }
});

it('matches the three new enum vocabularies to the implemented checks', function () {
    foreach ([
        [ActivityPublicationStatus::class, 'vip_activities', 'publication_status'],
        [ActivityRegistrationStatus::class, 'vip_activity_registrations', 'registration_status'],
        [NotificationDeliveryStatus::class, 'notifications', 'delivery_status'],
    ] as [$enum, $table, $column]) {
        $rows = DB::select("SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conrelid=?::regclass AND contype='c'", [$table]);
        $definition = collect($rows)->pluck('definition')->first(fn ($value) => str_contains($value, $column.' = ANY'));
        expect($definition)->not->toBeNull();
        preg_match_all("/'([^']+)'::text/", $definition, $values);
        expect($values[1])->toBe(array_map(fn ($case) => $case->value, $enum::cases()));
    }
});

it('accounts for exactly all twenty-three business mappings and all 343 amended physical fields and casts', function () {
    $plan = file_get_contents(base_path('tests/Fixtures/Contracts/model-mappings.md'));
    preg_match_all('/### 5\.\d+\. (\w+) → `(\w+)`\n(.*?)(?=\n### |\n## )/s', $plan, $sections, PREG_SET_ORDER);
    expect($sections)->toHaveCount(23);
    $fields = 0;
    $classes = [];
    foreach ($sections as $section) {
        $class = 'App\\Models\\'.$section[1];
        $classes[] = $class;
        $model = new $class;
        expect($model->getTable())->toBe($section[2]);
        preg_match_all('/^\| `([^`]+)` \| (.*?) \|/m', $section[3], $rows, PREG_SET_ORDER);
        $manifest = [];
        $casts = [];
        foreach ($rows as $row) {
            preg_match_all('/`(\w+)\??`/', $row[2], $columns);
            foreach ($columns[1] as $column) {
                expect($manifest)->not->toContain($column);
                $manifest[] = $column;
                if ($row[1] !== 'string (no cast)') {
                    $casts[$column] = str_ends_with($row[1], '::class') ? 'App\\Enums\\'.substr($row[1], 0, -7) : $row[1];
                }
            }
        }
        // Approved S5 additive amendment overlays the unchanged frozen model manifest.
        if ($section[2] === 'customers') {
            $manifest = [...$manifest, 'date_of_birth', 'home_address', 'phone_verified_at'];
            $casts += ['date_of_birth' => 'immutable_date:Y-m-d', 'phone_verified_at' => 'immutable_datetime'];
        }
        if ($section[2] === 'sun_transactions') {
            $manifest = [...$manifest, 'source_travel_day_fact_id', 'membership_history_id'];
        }
        if ($section[2] === 'departures') {
            $manifest[] = 'boat_ferry_amount';
            $casts['boat_ferry_amount'] = 'decimal:2';
        }
        if ($section[2] === 'booking_participants') {
            $manifest = [...$manifest, 'boat_ferry_amount', 'pricing_membership_status', 'vip_discount_rate_snapshot', 'vip_discount_setting_id', 'vip_discount_amount_snapshot'];
            $casts += ['boat_ferry_amount' => 'decimal:2', 'pricing_membership_status' => MembershipLevel::class,
                'vip_discount_rate_snapshot' => 'decimal:6', 'vip_discount_amount_snapshot' => 'decimal:2'];
        }
        $actual = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $section[2])->pluck('column_name')->all();
        expect($manifest)->toEqualCanonicalizing($actual)->and($model->getCasts())->toEqual($casts)
            ->and($model->getGuarded())->toBe(['*'])->and($model->getKeyType())->toBe('string')->and($model->getIncrementing())->toBeFalse();
        $fields += count($manifest);
    }
    expect($fields)->toBe(343);
    $inventory = array_map(fn ($file) => 'App\\Models\\'.basename($file, '.php'), glob(app_path('Models/*.php')));
    expect($inventory)->toEqualCanonicalizing([...$classes, AuthAccount::class])->toHaveCount(24);
});

it('completes all 68 business FK pairs plus technical identity and filtered Own navigation', function () {
    $plan = file_get_contents(base_path('tests/Fixtures/Contracts/model-mappings.md'));
    preg_match_all('/### 5\.\d+\. (\w+) → `(\w+)`\n(.*?)(?=\n### |\n## )/s', $plan, $sections, PREG_SET_ORDER);
    $forward = [];
    $tables = [];
    foreach ($sections as $section) {
        $tables[] = $section[2];
        $class = 'App\\Models\\'.$section[1];
        preg_match_all('/`(\w+)\(\)` → `(\w+)` via `(\w+)`/', $section[3], $relations, PREG_SET_ORDER);
        foreach ($relations as [, $method, $target, $fk]) {
            $relation = (new $class)->$method();
            expect($relation)->toBeInstanceOf(BelongsTo::class);
            expect($relation->getForeignKeyName())->toBe($fk)->and($relation->getOwnerKeyName())->toBe('id')
                ->and($relation->getRelated()::class)->toBe('App\\Models\\'.$target);
            $forward[] = [$section[2], $fk, $relation->getRelated()->getTable(), 'id'];
        }
    }
    expect($forward)->toHaveCount(68);
    foreach (['sourceTravelDayFact' => 'source_travel_day_fact_id', 'membershipHistory' => 'membership_history_id'] as $method => $fk) {
        $relation = (new SunTransaction)->$method();
        expect($relation)->toBeInstanceOf(BelongsTo::class);
        expect($relation->getForeignKeyName())->toBe($fk);
        $forward[] = ['sun_transactions', $fk, $relation->getRelated()->getTable(), 'id'];
    }
    expect($forward)->toHaveCount(70);
    $pricing = (new BookingParticipant)->pricingSetting();
    expect($pricing)->toBeInstanceOf(BelongsTo::class);
    expect($pricing->getForeignKeyName())->toBe('vip_discount_setting_id')
        ->and($pricing->getRelated()::class)->toBe(SystemSetting::class);
    $forward[] = ['booking_participants', 'vip_discount_setting_id', 'system_settings', 'id'];
    expect((new SystemSetting)->pricedParticipants()->getForeignKeyName())->toBe('vip_discount_setting_id');
    $actual = DB::select("SELECT t.relname AS source_table, sa.attname AS source_key, r.relname AS target_table, ta.attname AS target_key
        FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=t.relnamespace
        JOIN pg_class r ON r.oid=c.confrelid JOIN pg_attribute sa ON sa.attrelid=t.oid AND sa.attnum=c.conkey[1]
        JOIN pg_attribute ta ON ta.attrelid=r.oid AND ta.attnum=c.confkey[1] WHERE c.contype='f' AND n.nspname='public'");
    $actual = array_values(array_map(fn ($row) => [$row->source_table, $row->source_key, $row->target_table, $row->target_key],
        array_filter($actual, fn ($row) => in_array($row->source_table, $tables, true))));
    expect($forward)->toEqualCanonicalizing($actual);
    preg_match_all('/^\| `(\w+)\.(\w+)` \| `(\w+)\.(\w+)\(\)` \| `(\w+)` \|/m', $plan, $edges, PREG_SET_ORDER);
    expect($edges)->toHaveCount(68);
    foreach ($edges as [, $source, $fk, $target, $method, $kind]) {
        $class = 'App\\Models\\'.$target;
        $relation = (new $class)->$method();
        expect($relation)->toBeInstanceOf('Illuminate\\Database\\Eloquent\\Relations\\'.ucfirst($kind));
        expect($relation->getForeignKeyName())->toBe($fk)->and($relation->getLocalKeyName())->toBe('id')
            ->and($relation->getRelated()::class)->toBe('App\\Models\\'.$source);
    }
    foreach (['customer' => Customer::class, 'operator' => Operator::class] as $method => $class) {
        expect((new AuthAccount)->$method()->getRelated()::class)->toBe($class)
            ->and((new $class)->authAccount()->getRelated()::class)->toBe(AuthAccount::class);
    }
    $own = (new BookingParticipant)->ownRewardTransaction();
    expect($own)->toBeInstanceOf(HasOne::class);
    expect($own->getQuery()->getBindings())->toContain('own_travel_reward');
});
