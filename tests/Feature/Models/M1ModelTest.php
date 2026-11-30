<?php

use App\Enums\AuditActorKind;
use App\Enums\BookingStatus;
use App\Enums\DepartureStatus;
use App\Enums\FirstQualifyingState;
use App\Enums\MembershipLevel;
use App\Enums\MemberStatus;
use App\Enums\ParticipantTravelStatus;
use App\Enums\RegistrationState;
use App\Enums\SettingValueType;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingParticipant;
use App\Models\Customer;
use App\Models\Departure;
use App\Models\Operator;
use App\Models\SystemSetting;
use App\Models\Tour;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\IdentityAudit;

uses()->group('models', 'm1');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('M1 requires the isolated PostgreSQL database and schema owner.');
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

function m1Save(string $class, array $attributes): Model
{
    $model = new $class;
    foreach ($attributes as $key => $value) {
        $model->setAttribute($key, $value);
    }
    $model->save();

    return $model->refresh();
}

function m1Fixture(): array
{
    $customer = m0Customer();
    $operator = m0Operator();
    $tour = m1Save(Tour::class, ['title' => 'Original catalog']);
    $departure = m1Save(Departure::class, batch3Departure($tour->id));
    $booking = m1Save(Booking::class, ['departure_id' => $departure->id, 'booker_customer_id' => $customer->id, 'status' => BookingStatus::Pending]);
    $participant = m1Save(BookingParticipant::class, batch3Participant($booking->id, $customer->id));
    $audit = m1Save(AuditLog::class, ['entity_type' => 'tours', 'entity_id' => $tour->id, 'action' => 'test_evidence',
        'performed_by' => $operator->id, 'actor_kind' => AuditActorKind::Operator, 'performed_at' => '2026-09-15 01:02:03.123456',
        'reason' => 'Test evidence', 'operation_key' => (string) Str::uuid(), 'before_values' => (object) [], 'after_values' => (object) ['title' => 'Original catalog']]);
    $setting = m1Save(SystemSetting::class, ['setting_key' => 'sun_nzd_value', 'version' => 1, 'value_type' => SettingValueType::Decimal,
        'value' => '0.335000', 'effective_from' => '2026-09-01', 'changed_at' => '2026-09-01 01:02:03.123456', 'changed_by' => $operator->id, 'reason' => 'Test value']);

    return compact('customer', 'operator', 'tour', 'departure', 'booking', 'participant', 'audit', 'setting');
}

it('persists the exact M1 mapping with guarded UUID keys and only real timestamps', function (string $key, string $class, string $table, bool $timestamps) {
    $f = m1Fixture();
    $model = $f[$key];
    expect($model)->toBeInstanceOf($class)->not->toBeInstanceOf(Pivot::class);
    expect($model->getTable())->toBe($table)->and($model->getKeyName())->toBe('id')
        ->and($model->getKeyType())->toBe('string')->and($model->getIncrementing())->toBeFalse()
        ->and(Str::isUuid($model->getKey(), 4))->toBeTrue()->and($model->usesTimestamps())->toBe($timestamps)
        ->and($model->getCreatedAtColumn())->toBe($timestamps ? 'created_at' : null)
        ->and($model->getUpdatedAtColumn())->toBe($timestamps ? 'updated_at' : null)
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')
        ->and($model->getGuarded())->toBe(['*'])->and($model->getFillable())->toBe([])
        ->and($model->getTouchedRelations())->toBe([])->and($model->getConnectionName())->toBe('pgsql_runtime')
        ->and((new $class)->getConnectionName())->toBeNull();
    expect(fn () => $model->fill(['id' => (string) Str::uuid()]))->toThrow(MassAssignmentException::class);
    if ($timestamps) {
        expect($model->created_at)->toBeInstanceOf(CarbonImmutable::class)->and($model->updated_at)->toBeInstanceOf(CarbonImmutable::class);
    } else {
        expect($model->getAttributes())->not->toHaveKeys(['created_at', 'updated_at']);
    }
})->with([
    ['audit', AuditLog::class, 'audit_logs', false], ['setting', SystemSetting::class, 'system_settings', false],
    ['tour', Tour::class, 'tours', true], ['departure', Departure::class, 'departures', true],
    ['booking', Booking::class, 'bookings', true], ['participant', BookingParticipant::class, 'booking_participants', true],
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
})->with([AuditLog::class, SystemSetting::class, Tour::class, Departure::class, Booking::class, BookingParticipant::class]);

it('loads every M1 relationship and inverse with explicit keys and multiple owners', function () {
    $a = m1Fixture();
    // A second disjoint graph proves eager-load keys do not depend on the first parent instance.
    $b = m1FixtureWithoutSetting();
    foreach ([$a, $b] as $f) {
        $f['departure']->completed_confirmed_by = $f['operator']->id;
        $f['departure']->completed_confirmed_at = '2026-09-28';
        $f['departure']->completion_operation_key = (string) Str::uuid();
        $f['departure']->save();
        $f['participant']->status_recorded_by = $f['operator']->id;
        $f['participant']->travel_status = ParticipantTravelStatus::Travelled;
        $f['participant']->actual_completed_on = '2026-09-27';
        $f['participant']->completion_confirmed_at = '2026-09-28';
        $f['participant']->completion_confirmed_by = $f['operator']->id;
        $f['participant']->completion_source_key = (string) Str::uuid();
        // Canonical evidence updates carry the real matching audit, never a model observer.
        m1AuditedSave($f['participant'], $f['operator']);
        $f['customer']->first_qualifying_state = FirstQualifyingState::FirstConfirmed;
        $f['customer']->first_qualifying_participant_id = $f['participant']->id;
        $f['customer']->first_qualifying_completed_on = '2026-09-27';
        $f['customer']->first_qualifying_verified_by = $f['operator']->id;
        $f['customer']->first_qualifying_verified_at = '2026-09-28';
        m1AuditedSave($f['customer'], $f['operator']);
    }
    $participants = BookingParticipant::with(['booking.departure.tour', 'booking.booker', 'customer.firstQualifyingParticipant', 'statusRecorder', 'completionConfirmer', 'firstEvidenceCustomers'])->get()->keyBy('id');
    $operators = Operator::with(['performedAuditLogs', 'settingChanges', 'confirmedDepartures', 'recordedParticipantStatuses', 'confirmedParticipants'])->get()->keyBy('id');
    foreach ([$a, $b] as $f) {
        $p = $participants[$f['participant']->id];
        expect($p->booking->is($f['booking']))->toBeTrue()->and($p->booking->departure->is($f['departure']))->toBeTrue()
            ->and($p->booking->departure->tour->is($f['tour']))->toBeTrue()->and($p->booking->booker->is($f['customer']))->toBeTrue()
            ->and($p->customer->is($f['customer']))->toBeTrue()->and($p->customer->firstQualifyingParticipant->is($p))->toBeTrue()
            ->and($p->firstEvidenceCustomers->modelKeys())->toBe([$f['customer']->id])
            ->and($p->statusRecorder->is($f['operator']))->toBeTrue()->and($p->completionConfirmer->is($f['operator']))->toBeTrue()
            ->and($f['tour']->departures->modelKeys())->toBe([$f['departure']->id])
            ->and($f['departure']->bookings->modelKeys())->toBe([$f['booking']->id])
            ->and($f['departure']->completionConfirmer->is($f['operator']))->toBeTrue()
            ->and($f['booking']->participants->modelKeys())->toBe([$p->id])
            ->and($f['customer']->bookings->modelKeys())->toBe([$f['booking']->id])
            ->and($f['customer']->participations->modelKeys())->toBe([$p->id]);
        $op = $operators[$f['operator']->id];
        expect($op->confirmedDepartures->modelKeys())->toBe([$f['departure']->id])
            ->and($op->recordedParticipantStatuses->modelKeys())->toBe([$p->id])
            ->and($op->confirmedParticipants->modelKeys())->toBe([$p->id]);
    }
    expect($a['audit']->performedBy->is($a['operator']))->toBeTrue()
        ->and($operators[$a['operator']->id]->performedAuditLogs->contains('id', $a['audit']->id))->toBeTrue()
        ->and($a['setting']->changedBy->is($a['operator']))->toBeTrue()
        ->and($operators[$a['operator']->id]->settingChanges->modelKeys())->toBe([$a['setting']->id]);
});

function m1FixtureWithoutSetting(): array
{
    $customer = m0Customer();
    $operator = m0Operator();
    $tour = m1Save(Tour::class, ['title' => 'Other tour']);
    $departure = m1Save(Departure::class, batch3Departure($tour->id));
    $booking = m1Save(Booking::class, ['departure_id' => $departure->id, 'booker_customer_id' => $customer->id, 'status' => BookingStatus::Pending]);
    $participant = m1Save(BookingParticipant::class, batch3Participant($booking->id, $customer->id));

    return compact('customer', 'operator', 'tour', 'departure', 'booking', 'participant');
}

function m1AuditedSave(Model $model, Operator $operator): void
{
    DB::transaction(function () use ($model, $operator) {
        $table = $model->getTable();
        $before = json_decode(batch4Row($table, $model->getKey()));
        $model->save();
        m1Save(AuditLog::class, ['entity_type' => $table, 'entity_id' => $model->getKey(), 'action' => 'correct_evidence',
            'before_values' => $before, 'after_values' => json_decode(batch4Row($table, $model->getKey())),
            'performed_by' => $operator->id, 'actor_kind' => AuditActorKind::Operator, 'performed_at' => '2026-10-01',
            'reason' => 'Verified test evidence', 'operation_key' => (string) Str::uuid()]);
    });
}

it('preserves nullable identity links and rejects a cross-owner association through the composite FK', function () {
    $f = m1Fixture();
    expect($f['participant']->statusRecorder)->toBeNull()->and($f['participant']->completionConfirmer)->toBeNull()
        ->and($f['departure']->completionConfirmer)->toBeNull()->and($f['customer']->firstQualifyingParticipant)->toBeNull()
        ->and($f['customer']->authAccount)->toBeNull();
    $system = m1Save(AuditLog::class, ['entity_type' => 'customers', 'entity_id' => $f['customer']->id, 'action' => 'test', 'actor_kind' => AuditActorKind::System,
        'performed_at' => '2026-09-15', 'reason' => 'Test', 'operation_key' => (string) Str::uuid()]);
    expect($system->performedBy)->toBeNull()->and($system->before_values)->toBeNull();
    $other = new Customer;
    $other->display_name = 'Wrong owner';
    $other->firstQualifyingParticipant()->associate($f['participant']);
    $other->first_qualifying_state = FirstQualifyingState::FirstConfirmed;
    $other->first_qualifying_completed_on = '2026-09-27';
    $other->first_qualifying_verified_by = $f['operator']->id;
    $other->first_qualifying_verified_at = '2026-09-28';
    batch4Rejects(fn () => $other->save(), '23503');
});

it('preserves exact stored prices and captured membership independently of later catalog or identity changes', function () {
    $f = m1Fixture();
    $p = $f['participant'];
    $p->registration_state_snapshot = RegistrationState::Member;
    $p->member_status_snapshot = MemberStatus::Active;
    $p->membership_level_snapshot = MembershipLevel::Normal;
    $p->membership_snapshot_at = '2026-09-27 00:00:00.123456';
    $p->save();
    $f['departure']->tour_fee_amount = '999999999999.99';
    $f['departure']->save();
    $f['tour']->title = 'Changed catalog';
    $f['tour']->save();
    $f['customer']->display_name = 'Current identity';
    IdentityAudit::change($f['customer'], fn () => $f['customer']->save());
    $p->refresh();
    expect($p->tour_fee_amount)->toBe('100.00')->and($p->cash_amount)->toBe('120.00')
        ->and($p->sun_discount_amount_total)->toBe('0.00')->and($p->suns_used_total)->toBe(0)
        ->and($p->participant_identity_snapshot)->toBe('Guest at booking')
        ->and($p->membership_level_snapshot)->toBe(MembershipLevel::Normal);
    $p->membership_level_snapshot = MembershipLevel::VIP;
    batch4Rejects(fn () => $p->save());
    expect($p->snapshotManualGrant)->toBeNull();
});

it('keeps audit and setting facts append-only while preserving JSON objects and raw decimal setting text', function () {
    $f = m1Fixture();
    expect($f['audit']->before_values)->toBeInstanceOf(stdClass::class)
        ->and(json_encode($f['audit']->before_values))->toBe('{}')
        ->and($f['audit']->after_values->title)->toBe('Original catalog')
        ->and($f['audit']->performed_at->format('u'))->toBe('123456')
        ->and($f['setting']->value)->toBe('0.335000')->and($f['setting']->version)->toBe(1)
        ->and($f['setting']->changed_at)->toBeInstanceOf(CarbonImmutable::class);
    foreach ([$f['audit'], $f['setting']] as $model) {
        $model->reason = 'Forbidden rewrite';
        batch4Rejects(fn () => $model->save(), '42501');
        batch4Rejects(fn () => $model->delete(), '42501');
    }
    expect(method_exists($f['audit'], 'entity'))->toBeFalse();
});

it('keeps date-only completion and Auckland planned dates distinct from UTC instants and no-op timestamps', function () {
    $f = m1Fixture();
    $f['departure']->starts_at = CarbonImmutable::parse('2026-09-27T10:00:00.123456+13:00')->utc();
    $f['departure']->save();
    expect($f['departure']->fresh()->toArray()['start_date'])->toBe('2026-09-27')
        ->and($f['departure']->fresh()->starts_at->format('Y-m-d H:i:s.u'))->toBe('2026-09-26 21:00:00.123456');
    $p = m1Save(BookingParticipant::class, array_replace(batch3Participant($f['booking']->id, $f['customer']->id), [
        'id' => (string) Str::uuid7(), 'travel_status' => ParticipantTravelStatus::Travelled, 'actual_completed_on' => '2026-09-27',
    ]));
    expect($p->actual_completed_at)->toBeNull()->and($p->toArray()['actual_completed_on'])->toBe('2026-09-27');
    $original = $p->updated_at->format('Y-m-d H:i:s.u');
    $id = $p->id;
    $this->travel(2)->seconds();
    $p->save();
    expect($p->fresh()->updated_at->format('Y-m-d H:i:s.u'))->toBe($original)->and($p->fresh()->id)->toBe($id);
    $p->last_settlement_error = 'Test diagnostic';
    $p->save();
    expect($p->fresh()->updated_at->format('Y-m-d H:i:s.u'))->not->toBe($original);
    $this->travelBack();
});

it('filters only the approved stable scope predicates and preserves service boundaries', function () {
    $f = m1Fixture();
    $other = m1FixtureWithoutSetting();
    $other['departure']->status = DepartureStatus::Completed;
    $other['departure']->completed_confirmed_by = $other['operator']->id;
    $other['departure']->completed_confirmed_at = '2026-09-28';
    $other['departure']->completion_operation_key = (string) Str::uuid();
    $other['departure']->save();
    $confirmed = m1Save(Booking::class, ['departure_id' => $f['departure']->id, 'booker_customer_id' => $f['customer']->id, 'status' => BookingStatus::Confirmed, 'confirmed_at' => '2026-09-15']);
    $completed = m1Save(Booking::class, ['departure_id' => $f['departure']->id, 'booker_customer_id' => $f['customer']->id, 'status' => BookingStatus::Completed, 'completed_at' => '2026-09-28']);
    $travelled = m1Save(BookingParticipant::class, array_replace(batch3Participant($confirmed->id, $f['customer']->id), ['travel_status' => ParticipantTravelStatus::Travelled, 'actual_completed_on' => '2026-09-27']));
    expect(Departure::published()->forTour($f['tour']->id)->pluck('id')->all())->toBe([$f['departure']->id])
        ->and(Departure::completed()->pluck('id')->all())->toBe([$other['departure']->id])
        ->and(Booking::pending()->forDeparture($f['departure']->id)->pluck('id')->all())->toBe([$f['booking']->id])
        ->and(Booking::confirmed()->pluck('id')->all())->toBe([$confirmed->id])
        ->and(Booking::completed()->pluck('id')->all())->toBe([$completed->id])
        ->and(BookingParticipant::travelled()->forBooking($confirmed->id)->forCustomer($f['customer']->id)->pluck('id')->all())->toBe([$travelled->id])
        ->and(BookingParticipant::forCustomer($other['customer']->id)->pluck('id')->all())->toBe([$other['participant']->id])
        ->and(SystemSetting::forKey('sun_nzd_value')->pluck('id')->all())->toBe([$f['setting']->id])
        ->and(SystemSetting::forKey('missing')->count())->toBe(0)
        ->and(AuditLog::forTarget('tours', $f['tour']->id)->forOperation($f['audit']->operation_key)->pluck('id')->all())->toBe([$f['audit']->id])
        ->and(AuditLog::forTarget('customers', $f['tour']->id)->count())->toBe(0)
        ->and(AuditLog::forTarget('tours', $other['tour']->id)->count())->toBe(0);
    // Confirmed + unpaid and multiple participants over persisted capacity remain representable.
    expect(DB::table('payments')->count())->toBe(0)->and($f['departure']->capacity)->toBe(1)
        ->and(BookingParticipant::forCustomer($f['customer']->id)->count())->toBe(2);
});

it('does not treat a successful model save as completion before deferred financial validation', function () {
    $f = m1Fixture();
    $saved = false;
    try {
        DB::transaction(function () use ($f, &$saved) {
            $f['participant']->suns_used_total = 1;
            $f['participant']->save();
            $saved = true;
        });
        test()->fail('Unallocated Suns committed.');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe('23514');
    }
    expect($saved)->toBeTrue()->and($f['participant']->fresh()->suns_used_total)->toBe(0);
});
