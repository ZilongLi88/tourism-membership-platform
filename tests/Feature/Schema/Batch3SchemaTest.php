<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch3');

function batch3MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(
        fn ($path) => 'database/migrations/'.basename($path),
        array_merge(glob(database_path('migrations/2026_09_12_*.php')), glob(database_path('migrations/2026_09_13_0000*.php')), glob(database_path('migrations/2026_09_13_0100*.php'))),
    )], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Batch 3 requires the isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', batch3MigrationOptions())->assertExitCode(0);
});

function batch3Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function batch3Fixture(): array
{
    $customer = batch3Insert('customers', ['display_name' => 'Guest']);
    $operator = batch3Insert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $tour = batch3Insert('tours', ['title' => 'Trip']);
    $departure = batch3Insert('departures', batch3Departure($tour));
    $booking = batch3Insert('bookings', ['departure_id' => $departure, 'booker_customer_id' => $customer, 'status' => 'Pending']);
    $participant = batch3Insert('booking_participants', batch3Participant($booking, $customer));

    return compact('customer', 'operator', 'tour', 'departure', 'booking', 'participant');
}

function batch3Departure(string $tour): array
{
    return ['tour_id' => $tour, 'starts_at' => '2026-09-26 22:00:00+00', 'ends_at' => '2026-09-27 06:00:00+00',
        'start_date' => '2026-09-27', 'end_date' => '2026-09-27', 'capacity' => 1, 'tour_fee_amount' => '100.00', 'status' => 'Published'];
}

function batch3Participant(string $booking, string $customer): array
{
    return ['booking_id' => $booking, 'customer_id' => $customer, 'participant_identity_snapshot' => 'Guest at booking',
        'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-13 00:00:00+00', 'tour_fee_amount' => '100.00',
        'ticket_fee_amount' => '20.00', 'cash_amount' => '120.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-13 00:00:00+00', 'currency' => 'NZD'];
}

function batch3Rejects(Closure $write, string $state = '23514'): void
{
    try {
        DB::transaction($write);
        test()->fail('Invalid schema write was accepted.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0])->toBe($state);
    }
}

it('migrates cleanly and reverses the five-file batch without removing earlier data', function () {
    $f = batch3Fixture();
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    $expected = ['audit_logs', 'auth_accounts', 'booking_participants', 'bookings', 'cache', 'cache_locks', 'customers', 'departures', 'failed_jobs', 'jobs', 'manual_vip_grants', 'migrations', 'operators', 'password_reset_tokens', 'sessions', 'system_settings', 'tours'];
    expect($tables())->toBe($expected);
    expect(DB::table('migrations')->count())->toBe(18);
    $this->artisan('migrate:rollback', batch3MigrationOptions(['--step' => 5]))->assertExitCode(0);
    expect(Schema::hasTable('tours'))->toBeFalse();
    expect(DB::table('customers')->where('id', $f['customer'])->exists())->toBeTrue();
    expect(DB::selectOne("SELECT to_regprocedure('public.validate_departure_calendar()') AS name")->name)->toBeNull();
    expect(DB::selectOne("SELECT to_regprocedure('public.validate_participant_completion_date()') AS name")->name)->toBeNull();
    $this->artisan('migrate', batch3MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate', batch3MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    $this->artisan('migrate:reset', batch3MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch3MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:fresh', batch3MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_intersect($tables(), $matches[1]))->toHaveCount(9);
});

it('matches every frozen column type nullability precision and default directly', function () {
    $schema = file_get_contents(base_path('tests/Fixtures/Contracts/physical-columns.md'));
    $total = 0;
    foreach (['tours' => 5, 'departures' => 15, 'bookings' => 9, 'booking_participants' => 37] as $table => $count) {
        $section = explode("\n### ", explode('`'.$table."`\n", $schema, 2)[1], 2)[0];
        preg_match_all('/^\| `([^`]+)` \| `([^`]+)` \| (No|Yes) \|.*?\| ([^|]+) \|$/m', $section, $fields, PREG_SET_ORDER);
        expect($fields)->toHaveCount($count);
        $actual = DB::select('SELECT attname, format_type(atttypid, atttypmod) AS type, attnotnull, pg_get_expr(d.adbin,d.adrelid) AS default_value FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum WHERE a.attrelid=?::regclass AND a.attnum>0 AND NOT a.attisdropped ORDER BY a.attnum', ['public.'.$table]);
        expect($actual)->toHaveCount($count);
        foreach ($fields as $i => $field) {
            expect($actual[$i]->attname)->toBe($field[1]);
            expect($actual[$i]->type)->toBe(str_replace('timestamptz(6)', 'timestamp(6) with time zone', $field[2]));
            expect($actual[$i]->attnotnull)->toBe($field[3] === 'No');
            if (str_starts_with($field[4], 'now()')) {
                expect(strtolower($actual[$i]->default_value))->toBeIn(['current_timestamp', 'now()']);
            } else {
                expect($actual[$i]->default_value)->toBeNull();
            }
        }
        $total += $count;
    }
    expect($total)->toBe(66);
});

it('installs exact keys indexes composites and only the Batch 3 calendar guards', function () {
    $tables = ['tours', 'departures', 'bookings', 'booking_participants'];
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', $tables)->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe([
        'ix_bookings_booker_created', 'ix_bookings_departure_status', 'ix_departures_status_start', 'ix_departures_tour_start',
        'ix_participants_booking_status', 'ix_participants_customer', 'ix_participants_settlement',
        'pk_booking_participants', 'pk_bookings', 'pk_departures', 'pk_tours',
        'uq_booking_participants_completion_source_key', 'uq_booking_participants_id_booking', 'uq_booking_participants_id_customer', 'uq_departures_completion_operation_key',
    ]);
    expect($indexes['ix_participants_settlement'])->toContain('WHERE (completion_confirmed_at IS NOT NULL)');
    expect($indexes['ix_bookings_booker_created'])->toContain('(booker_customer_id, created_at DESC, id)');
    $fks = DB::select("SELECT conname, pg_get_constraintdef(oid) AS definition, confdeltype, confupdtype, confmatchtype, condeferrable, convalidated FROM pg_constraint WHERE contype='f' AND (conrelid IN ('departures'::regclass,'bookings'::regclass,'booking_participants'::regclass) OR conname='fk_customers_first_participant_owner')");
    expect($fks)->toHaveCount(10);
    foreach ($fks as $fk) {
        expect($fk->confdeltype)->toBe('r');
        expect($fk->confupdtype)->toBe('r');
        expect($fk->confmatchtype)->toBe('s');
        expect($fk->condeferrable)->toBeFalse();
        expect($fk->convalidated)->toBeTrue();
    }
    $definitions = collect($fks)->pluck('definition', 'conname');
    expect($definitions['fk_customers_first_participant_owner'])->toContain('FOREIGN KEY (first_qualifying_participant_id, id) REFERENCES booking_participants(id, customer_id)');
    expect($definitions['fk_booking_participants_grant_owner'])->toContain('FOREIGN KEY (snapshot_manual_grant_id, customer_id) REFERENCES manual_vip_grants(id, customer_id)');
    $triggers = DB::select("SELECT tgname FROM pg_trigger WHERE NOT tgisinternal AND tgrelid IN ('tours'::regclass,'departures'::regclass,'bookings'::regclass,'booking_participants'::regclass) ORDER BY tgname");
    expect(array_column($triggers, 'tgname'))->toBe(['trg_booking_participants_calendar', 'trg_departures_calendar']);
});

it('rejects dangling scalar FKs and reverse parent deletion and key updates', function (string $table, string $column, string $parent, string $fixtureKey) {
    $f = batch3Fixture();
    $id = $f[match ($table) {
        'departures' => 'departure', 'bookings' => 'booking', default => 'participant'
    }];
    DB::table($table)->where('id', $id)->update([$column => $f[$fixtureKey]]);
    batch3Rejects(fn () => DB::table($table)->where('id', $id)->update([$column => (string) Str::uuid()]), '23503');
    batch3Rejects(fn () => DB::table($parent)->where('id', $f[$fixtureKey])->delete(), '23001');
    batch3Rejects(fn () => DB::table($parent)->where('id', $f[$fixtureKey])->update(['id' => (string) Str::uuid()]), '23001');
})->with([
    ['departures', 'tour_id', 'tours', 'tour'], ['bookings', 'departure_id', 'departures', 'departure'],
    ['bookings', 'booker_customer_id', 'customers', 'customer'], ['booking_participants', 'booking_id', 'bookings', 'booking'],
    ['booking_participants', 'customer_id', 'customers', 'customer'], ['booking_participants', 'status_recorded_by', 'operators', 'operator'],
]);

it('enforces confirmation actor FKs for both departures and participants', function () {
    $f = batch3Fixture();
    foreach (['departures' => ['id' => $f['departure'], 'status' => 'Completed', 'completed_confirmed_at' => '2026-09-28', 'completion_operation_key' => 'departure', 'completed_confirmed_by' => $f['operator']],
        'booking_participants' => ['id' => $f['participant'], 'travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-28', 'completion_source_key' => 'participant', 'completion_confirmed_by' => $f['operator']]] as $table => $data) {
        $id = $data['id'];
        unset($data['id']);
        $actor = $table === 'departures' ? 'completed_confirmed_by' : 'completion_confirmed_by';
        batch3Rejects(fn () => DB::table($table)->where('id', $id)->update(array_replace($data, [$actor => (string) Str::uuid()])), '23503');
        DB::table($table)->where('id', $id)->update($data);
    }
    batch3Rejects(fn () => DB::table('operators')->where('id', $f['operator'])->delete(), '23001');
    batch3Rejects(fn () => DB::table('operators')->where('id', $f['operator'])->update(['id' => (string) Str::uuid()]), '23001');
});

it('closes first-participant ownership while allowing unlinked historical evidence', function () {
    $f = batch3Fixture();
    $other = batch3Insert('customers', ['display_name' => 'Other guest']);
    $evidence = ['first_qualifying_state' => 'FirstConfirmed', 'first_qualifying_completed_on' => '2026-09-27', 'first_qualifying_verified_by' => $f['operator'], 'first_qualifying_verified_at' => '2026-09-28', 'first_qualifying_source_reference' => 'historical'];
    DB::table('customers')->where('id', $other)->update($evidence);
    batch3Rejects(fn () => DB::table('customers')->where('id', $other)->update(['first_qualifying_participant_id' => $f['participant']]), '23503');
    batch3Rejects(fn () => DB::table('customers')->where('id', $other)->update(['first_qualifying_participant_id' => (string) Str::uuid()]), '23503');
    DB::table('customers')->where('id', $f['customer'])->update($evidence + ['first_qualifying_participant_id' => $f['participant']]);
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->delete(), '23001');
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['customer_id' => $other]), '23001');
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['id' => (string) Str::uuid()]), '23001');
    expect(DB::table('customers')->where('id', $other)->value('first_qualifying_participant_id'))->toBeNull();
});

it('uses a nullable composite grant FK without allowing another travelers grant', function () {
    $f = batch3Fixture();
    $other = batch3Insert('customers', ['display_name' => 'Other']);
    $grant = batch3Insert('manual_vip_grants', ['customer_id' => $f['customer'], 'granted_by' => $f['operator'], 'granted_at' => '2026-09-12', 'effective_from' => '2026-09-12 12:00:00+00', 'expires_at' => '2027-09-12 12:00:00+00', 'reason' => 'Approved', 'source_key' => 'grant']);
    $snapshot = ['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP', 'membership_snapshot_at' => '2026-09-27', 'snapshot_qualification_source' => 'manual_grant', 'snapshot_manual_grant_id' => $grant];
    DB::table('booking_participants')->where('id', $f['participant'])->update($snapshot);
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['customer_id' => $other]), '23503');
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['snapshot_manual_grant_id' => (string) Str::uuid()]), '23503');
    // Grant's existing immutable guard independently rejects DELETE/UPDATE before its FK.
    batch3Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant)->delete());
    DB::table('booking_participants')->where('id', $f['participant'])->update(['snapshot_qualification_source' => 'rolling', 'snapshot_manual_grant_id' => null]);
    expect(DB::table('booking_participants')->value('snapshot_manual_grant_id'))->toBeNull();
});

it('rejects invalid row contracts without unsafe NULL implications', function (string $table, array $change) {
    $f = batch3Fixture();
    $id = $f[match ($table) {
        'tours' => 'tour', 'departures' => 'departure', 'bookings' => 'booking', default => 'participant'
    }];
    batch3Rejects(fn () => DB::table($table)->where('id', $id)->update($change));
})->with([
    ['tours', ['title' => '  ']], ['tours', ['created_at' => 'infinity']],
    ['departures', ['status' => 'Unknown']], ['departures', ['capacity' => -1]], ['departures', ['tour_fee_amount' => '-0.01']],
    ['departures', ['ticket_fee_amount' => 'NaN']], ['departures', ['starts_at' => 'infinity']], ['departures', ['end_date' => '-infinity']],
    ['departures', ['end_date' => '2026-09-26', 'ends_at' => '2026-09-26 06:00:00+00']],
    ['departures', ['start_date' => '2026-09-26']], ['departures', ['status' => 'Completed']],
    ['departures', ['completion_operation_key' => 'partial']],
    ['bookings', ['status' => 'Paid']], ['bookings', ['status' => 'Confirmed']], ['bookings', ['status' => 'Completed']], ['bookings', ['status' => 'Cancelled']], ['bookings', ['confirmed_at' => 'infinity']],
    ['booking_participants', ['travel_status' => 'Completed']], ['booking_participants', ['participant_identity_snapshot' => '']],
    ['booking_participants', ['completion_confirmed_at' => '2026-09-28']], ['booking_participants', ['actual_completed_at' => '2026-09-27']],
    ['booking_participants', ['actual_completed_at' => '2026-09-27 12:00:00+00', 'actual_completed_on' => '2026-09-27']],
    ['booking_participants', ['actual_completed_on' => 'infinity']], ['booking_participants', ['registration_state_snapshot' => 'Guest']],
    ['booking_participants', ['membership_snapshot_at' => '2026-09-27']],
    ['booking_participants', ['membership_snapshot_at' => '2026-09-27', 'registration_state_snapshot' => 'Member']],
    ['booking_participants', ['membership_snapshot_at' => '2026-09-27', 'registration_state_snapshot' => 'Guest', 'member_status_snapshot' => 'Active']],
    ['booking_participants', ['membership_snapshot_at' => '2026-09-27', 'registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP', 'snapshot_qualification_source' => 'manual_grant']],
    ['booking_participants', ['own_reward_rate' => -1]], ['booking_participants', ['own_qualifying_travel_days' => -1]], ['booking_participants', ['own_calculated_suns' => -1]],
    ['booking_participants', ['own_eligibility_outcome' => 'Eligible']], ['booking_participants', ['own_eligibility_outcome' => 'Ineligible']],
    ['booking_participants', ['own_eligibility_outcome' => 'Ineligible', 'own_calculated_suns' => 0, 'own_outcome_reason' => ' ']],
    ['booking_participants', ['own_settled_at' => '2026-09-28']], ['booking_participants', ['settlement_status' => 'Succeeded']],
    ['booking_participants', ['tour_fee_amount' => '-0.01']], ['booking_participants', ['ticket_fee_amount' => 'NaN']],
    ['booking_participants', ['cash_amount' => '-0.01']], ['booking_participants', ['suns_used_total' => -1]],
    ['booking_participants', ['sun_discount_amount_total' => '100.01']], ['booking_participants', ['currency' => 'USD']],
    ['booking_participants', ['price_snapshot_at' => 'infinity']], ['booking_participants', ['own_reward_rule_version' => '']],
]);

it('retains guest identity and historical prices independently of current reference state', function () {
    $f = batch3Fixture();
    expect(DB::table('auth_accounts')->count())->toBe(0);
    $snapshot = ['membership_snapshot_at' => '2026-09-27', 'registration_state_snapshot' => 'Guest', 'own_eligibility_outcome' => 'PendingDecision'];
    DB::table('booking_participants')->where('id', $f['participant'])->update($snapshot);
    $before = DB::table('booking_participants')->where('id', $f['participant'])->first();
    DB::table('customers')->where('id', $f['customer'])->update(['registered_at' => '2026-10-01', 'registration_source' => 'later', 'member_status' => 'Active', 'display_name' => 'New name']);
    DB::table('departures')->where('id', $f['departure'])->update(['tour_fee_amount' => '999.00']);
    DB::table('tours')->where('id', $f['tour'])->update(['title' => 'Renamed']);
    expect(DB::table('booking_participants')->where('id', $f['participant'])->first())->toEqual($before);
    expect($before->own_calculated_suns)->toBeNull();
    expect($before->member_status_snapshot)->toBeNull();
    // Capture/correction/settled-snapshot write guards are assigned to Batches 4/6.
});

it('stores per-participant attendance and date-only confirmed completion independently of booking state', function () {
    $f = batch3Fixture();
    $second = batch3Insert('booking_participants', batch3Participant($f['booking'], $f['customer']));
    DB::table('bookings')->where('id', $f['booking'])->update(['status' => 'Completed', 'completed_at' => '2026-09-28']);
    expect(DB::table('booking_participants')->where('id', $f['participant'])->value('travel_status'))->toBe('Booked');
    $evidence = ['completion_confirmed_at' => '2026-09-28', 'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'completion', 'actual_completed_on' => '2026-09-27'];
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update($evidence));
    DB::table('booking_participants')->where('id', $f['participant'])->update($evidence + ['travel_status' => 'Travelled']);
    DB::table('booking_participants')->where('id', $second)->update(['travel_status' => 'NoShow']);
    expect(DB::table('booking_participants')->where('id', $f['participant'])->value('actual_completed_at'))->toBeNull();
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['travel_status' => 'Cancelled']));
    DB::table('bookings')->where('id', $f['booking'])->update(['status' => 'Cancelled', 'cancelled_at' => '2026-09-29']);
    expect(DB::table('bookings')->value('completed_at'))->not->toBeNull();
    // Admin timing/authorization is deliberately not inferred from the database clock.
});

it('enforces nullable completion key uniqueness and key bounds', function () {
    $f = batch3Fixture();
    foreach (['departures', 'booking_participants'] as $table) {
        $participant = $table === 'booking_participants';
        $base = $participant ? batch3Participant($f['booking'], $f['customer']) : batch3Departure($f['tour']);
        $second = batch3Insert($table, $base); // Multiple NULL keys and duplicate Tour/Booking associations are legal.
        $key = $participant ? 'completion_source_key' : 'completion_operation_key';
        $changes = $participant ? ['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-28', 'completion_confirmed_by' => $f['operator']] : ['status' => 'Completed', 'completed_confirmed_at' => '2026-09-28', 'completed_confirmed_by' => $f['operator']];
        $first = $f[$participant ? 'participant' : 'departure'];
        DB::table($table)->where('id', $first)->update($changes + [$key => str_repeat('a', 512)]);
        batch3Rejects(fn () => DB::table($table)->where('id', $second)->update($changes + [$key => str_repeat('a', 512)]), '23505');
        batch3Rejects(fn () => DB::table($table)->where('id', $second)->update($changes + [$key => str_repeat('a', 513)]));
        batch3Rejects(fn () => DB::table($table)->where('id', $second)->update($changes + [$key => ' ']));
    }
});

it('leaves cross-row seat capacity payment and allocation reconciliation to their approved later boundaries', function () {
    $f = batch3Fixture();
    foreach (range(1, 3) as $i) {
        $booking = batch3Insert('bookings', ['departure_id' => $f['departure'], 'booker_customer_id' => $f['customer'], 'status' => 'Confirmed', 'confirmed_at' => '2026-09-13']);
        batch3Insert('booking_participants', batch3Participant($booking, $f['customer']));
    }
    expect(DB::table('bookings')->where('status', 'Confirmed')->count())->toBe(3);
    expect(DB::table('departures')->value('capacity'))->toBe(1);
    DB::table('departures')->where('id', $f['departure'])->update(['capacity' => 0]);
    DB::table('departures')->where('id', $f['departure'])->update(['capacity' => null]);
    // Future BookingService must lock Departure and count authorized seat-consuming states.
    // No price equation is approved; allocation aggregate guards arrive with Batch 6.
    DB::table('booking_participants')->where('id', $f['participant'])->update(['cash_amount' => '7.00', 'suns_used_total' => 5, 'sun_discount_amount_total' => '3.00']);
    foreach (['payments', 'sun_redemption_allocations', 'travel_day_facts', 'membership_history'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    expect(Schema::hasColumn('booking_participants', 'departure_id'))->toBeFalse();
    // Departure is derived through the sole Booking FK; no second departure link can disagree.
});

it('preserves unresolved and decided Own row evidence without implementing award calculations', function () {
    $f = batch3Fixture();
    $id = $f['participant'];
    DB::table('booking_participants')->where('id', $id)->update([
        'membership_snapshot_at' => '2026-09-27', 'registration_state_snapshot' => 'Member',
        'member_status_snapshot' => 'Inactive', 'membership_level_snapshot' => 'Normal',
        'own_eligibility_outcome' => 'PendingDecision',
    ]);
    expect(DB::table('booking_participants')->value('own_calculated_suns'))->toBeNull();
    $decision = ['own_eligibility_outcome' => 'Eligible', 'own_reward_rate' => 2, 'own_qualifying_travel_days' => 1,
        'own_calculated_suns' => 2, 'own_reward_rule_version' => 'v1'];
    foreach (['own_reward_rate', 'own_qualifying_travel_days', 'own_calculated_suns', 'own_reward_rule_version'] as $field) {
        batch3Rejects(fn () => DB::table('booking_participants')->where('id', $id)->update(array_replace($decision, [$field => null])));
    }
    DB::table('booking_participants')->where('id', $id)->update($decision);
    DB::table('booking_participants')->where('id', $id)->update(['own_eligibility_outcome' => 'Ineligible', 'own_calculated_suns' => 0, 'own_outcome_reason' => 'Not eligible']);
    DB::table('booking_participants')->where('id', $id)->update([
        'travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-28',
        'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'no-award',
        'own_settled_at' => '2026-09-28', 'settlement_status' => 'Succeeded',
    ]);
    batch3Rejects(fn () => DB::table('booking_participants')->where('id', $id)->update(['own_eligibility_outcome' => 'PendingDecision']));
    expect(DB::table('booking_participants')->value('own_calculated_suns'))->toBe(0);
    // Eligibility, source rule equations and successful related outputs are not activated by this row contract.
});

it('validates Auckland calendar dates independently of session timezone at DST boundaries', function () {
    $f = batch3Fixture();
    foreach (['UTC', 'America/Los_Angeles'] as $timezone) {
        DB::transaction(function () use ($f, $timezone) {
            DB::select("SELECT set_config('TimeZone', ?, true)", [$timezone]);
            DB::table('departures')->where('id', $f['departure'])->update([
                'starts_at' => '2026-04-04 13:30:00+00', 'ends_at' => '2026-04-04 14:30:00+00',
                'start_date' => '2026-04-05', 'end_date' => '2026-04-05',
            ]);
            DB::table('booking_participants')->where('id', $f['participant'])->update([
                'actual_completed_at' => '2026-09-27 11:00:00+00', 'actual_completed_on' => '2026-09-28',
            ]);
            batch3Rejects(fn () => DB::table('departures')->where('id', $f['departure'])->update(['end_date' => '2026-04-04']));
            batch3Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['actual_completed_on' => '2026-09-27']));
        });
    }
});

it('installs all named row checks and rejects special values across every date and numeric column', function () {
    $f = batch3Fixture();
    foreach (['tours' => ['tour', 3], 'departures' => ['departure', 16], 'bookings' => ['booking', 7], 'booking_participants' => ['participant', 39]] as $table => [$key, $count]) {
        $checks = DB::select("SELECT conname, convalidated FROM pg_constraint WHERE contype='c' AND conrelid=?::regclass", [$table]);
        expect($checks)->toHaveCount($count);
        foreach ($checks as $check) {
            expect($check->conname)->toStartWith('ck_'.$table.'_');
            expect(strlen($check->conname))->toBeLessThanOrEqual(63);
            expect($check->convalidated)->toBeTrue();
        }
        $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->get();
        foreach ($columns as $column) {
            if (in_array($column->data_type, ['timestamp with time zone', 'date'], true)) {
                batch3Rejects(fn () => DB::table($table)->where('id', $f[$key])->update([$column->column_name => 'infinity']));
            }
            if ($column->data_type === 'numeric') {
                batch3Rejects(fn () => DB::table($table)->where('id', $f[$key])->update([$column->column_name => 'NaN']));
                batch3Rejects(fn () => DB::table($table)->where('id', $f[$key])->update([$column->column_name => 'Infinity']), '22003');
            }
        }
    }
});
