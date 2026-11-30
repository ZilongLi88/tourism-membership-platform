<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch7');

function batch7MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($path) => 'database/migrations/'.basename($path), array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) < '2026_09_14_060000'))], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Batch 7 requires the isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', batch7MigrationOptions())->assertExitCode(0);
});

function batch7RejectsReferenceChange(Closure $write): void
{
    try {
        DB::transaction($write);
        test()->fail('Referenced parent mutation was accepted.');
    } catch (QueryException $e) {
        // PostgreSQL distinguishes RESTRICT violations from general FK violations.
        expect($e->errorInfo[0])->toBeIn(['23001', '23503']);
    }
}

function batch7Activity(array $f, array $changes = []): array
{
    return array_replace(['title' => 'VIP gathering', 'starts_at' => '2026-10-01 06:00:00+00', 'capacity' => 1, 'publication_status' => 'Published', 'created_by' => $f['operator']], $changes);
}
function batch7Fixture(): array
{
    $f = ['customer' => batch3Insert('customers', ['display_name' => 'Customer']), 'operator' => batch3Insert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin'])];
    $f['activity'] = batch3Insert('vip_activities', batch7Activity($f));

    return $f;
}
function batch7Registration(array $f, array $changes = []): array
{
    return array_replace(['activity_id' => $f['activity'], 'customer_id' => $f['customer'], 'registration_status' => 'Confirmed', 'registered_at' => '2026-09-14', 'confirmed_at' => '2026-09-15', 'membership_level_snapshot' => 'VIP', 'qualification_source_snapshot' => 'rolling', 'qualifying_days_snapshot' => 12, 'qualification_rule_version' => 'rolling-v1', 'confirmation_operation_key' => (string) Str::uuid()], $changes);
}
function batch7Notification(array $f, array $changes = []): array
{
    return array_replace(['source_type' => 'VipActivityRegistration', 'source_id' => (string) Str::uuid(), 'source_key' => (string) Str::uuid(), 'recipient_customer_id' => $f['customer'], 'notification_type' => 'activity_confirmed', 'payload' => json_encode(['channel' => 'in_app', 'message' => 'Place confirmed']), 'delivery_status' => 'Pending'], $changes);
}
function batch7Lease(string $token, array $changes = []): array
{
    return array_replace(['delivery_status' => 'Processing', 'locked_at' => '2026-09-15 00:00:00+00', 'lease_expires_at' => '2026-09-15 00:05:00+00', 'claim_token' => $token, 'attempt_count' => DB::raw('attempt_count + 1')], $changes);
}
function batch7Acknowledgement(): array
{
    return ['delivery_status' => 'Delivered', 'delivered_at' => '2026-09-15 00:02:00+00', 'locked_at' => null, 'lease_expires_at' => null, 'claim_token' => null];
}

it('migrates the four-file batch fresh and reverses then rebuilds all frozen entities', function () {
    $f = batch7Fixture();
    expect(DB::table('migrations')->count())->toBe(39);
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    $expected = $tables();
    expect($expected)->toHaveCount(31);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_intersect($tables(), $matches[1]))->toHaveCount(23);
    $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $matches[1])->count();
    expect($columns)->toBe(332);
    expect(array_values(array_diff($tables(), $matches[1])))->toBe(['auth_accounts', 'cache', 'cache_locks', 'failed_jobs', 'jobs', 'migrations', 'password_reset_tokens', 'sessions']);
    $this->artisan('migrate:rollback', batch7MigrationOptions(['--step' => 4]))->assertExitCode(0);
    expect(Schema::hasTable('vip_activities'))->toBeFalse();
    expect(Schema::hasTable('sun_returns'))->toBeTrue();
    expect(DB::table('customers')->where('id', $f['customer'])->exists())->toBeTrue();
    foreach (['guard_activity_registration_snapshot()', 'validate_activity_grant_capture()', 'guard_notification_event()'] as $function) {
        expect(DB::selectOne('SELECT to_regprocedure(?) AS name', ['public.'.$function])->name)->toBeNull();
    }
    $this->artisan('migrate', batch7MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate', batch7MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:reset', batch7MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch7MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:fresh', batch7MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
});

it('matches all forty-one frozen columns including exact nullable and default contracts', function () {
    $schema = file_get_contents(base_path('tests/Fixtures/Contracts/physical-columns.md'));
    foreach (['vip_activities' => 11, 'vip_activity_registrations' => 14, 'notifications' => 16] as $table => $count) {
        $section = explode("\n### ", explode('`'.$table."`\n", $schema, 2)[1], 2)[0];
        preg_match_all('/^\| `([^`]+)` \| `([^`]+)` \| (No|Yes) \|.*?\| ([^|]+) \|$/m', $section, $fields, PREG_SET_ORDER);
        expect($fields)->toHaveCount($count);
        $actual = DB::select('SELECT attname, format_type(atttypid,atttypmod) AS type, attnotnull, pg_get_expr(d.adbin,d.adrelid) AS default_value FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum WHERE a.attrelid=?::regclass AND a.attnum>0 AND NOT a.attisdropped ORDER BY a.attnum', [$table]);
        expect($actual)->toHaveCount($count);
        foreach ($fields as $i => $field) {
            expect($actual[$i]->attname)->toBe($field[1]);
            expect($actual[$i]->type)->toBe(str_replace('timestamptz(6)', 'timestamp(6) with time zone', $field[2]));
            expect($actual[$i]->attnotnull)->toBe($field[3] === 'No');
            if (str_starts_with($field[4], 'now()')) {
                expect(strtolower($actual[$i]->default_value))->toBeIn(['now()', 'current_timestamp']);
            } elseif ($field[4] === '0') {
                expect($actual[$i]->default_value)->toBe('0');
            } else {
                expect($actual[$i]->default_value)->toBeNull();
            }
        }
    }
    expect(DB::selectOne('SHOW TimeZone')->TimeZone)->toBe('UTC');
});

it('has the exact FK unique index and deferred grant guard manifest', function () {
    $tables = ['vip_activities', 'vip_activity_registrations', 'notifications'];
    $fks = DB::select("SELECT conname, confdeltype, confupdtype, confmatchtype, condeferrable, convalidated, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype='f' AND conrelid IN ('vip_activities'::regclass,'vip_activity_registrations'::regclass,'notifications'::regclass)");
    expect($fks)->toHaveCount(5);
    foreach ($fks as $fk) {
        expect($fk->confdeltype)->toBe('r');
        expect($fk->confupdtype)->toBe('r');
        expect($fk->confmatchtype)->toBe('s');
        expect($fk->condeferrable)->toBeFalse();
        expect($fk->convalidated)->toBeTrue();
    }
    $definitions = collect($fks)->pluck('definition', 'conname');
    expect($definitions['fk_activity_registration_grant_owner'])->toContain('FOREIGN KEY (manual_grant_id_snapshot, customer_id) REFERENCES manual_vip_grants(id, customer_id)');
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', $tables)->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe(['ix_activities_publication_start', 'ix_activity_registration_customer', 'ix_notifications_inbox', 'ix_notifications_lease', 'ix_notifications_pending', 'pk_notifications', 'pk_vip_activities', 'pk_vip_activity_registrations', 'uq_activity_customer', 'uq_notification_source_recipient_type']);
    expect($indexes['uq_activity_customer'])->toContain('(activity_id, customer_id)');
    expect($indexes['uq_notification_source_recipient_type'])->toContain('(source_key, recipient_customer_id, notification_type)');
    expect($indexes['ix_activities_publication_start'])->toContain('(publication_status, starts_at)');
    expect($indexes['ix_activity_registration_customer'])->toContain('(customer_id, registered_at DESC, id)');
    expect($indexes['ix_notifications_inbox'])->toContain('(recipient_customer_id, created_at DESC, id)');
    expect($indexes['ix_notifications_pending'])->toContain('WHERE', 'Pending', 'Failed')->not->toContain('now()');
    expect($indexes['ix_notifications_lease'])->toContain('(lease_expires_at, id)', "WHERE (delivery_status = 'Processing'::text)");
    $trigger = DB::selectOne("SELECT tgdeferrable,tginitdeferred FROM pg_trigger WHERE tgname='ct_activity_registration_grant'");
    expect($trigger->tgdeferrable)->toBeTrue();
    expect($trigger->tginitdeferred)->toBeTrue();
    foreach (['vip_activities' => 9, 'vip_activity_registrations' => 16, 'notifications' => 17] as $table => $count) {
        $checks = DB::select("SELECT conname,convalidated FROM pg_constraint WHERE contype='c' AND conrelid=?::regclass", [$table]);
        expect($checks)->toHaveCount($count);
        foreach ($checks as $check) {
            expect($check->convalidated)->toBeTrue();
            expect(strlen($check->conname))->toBeLessThanOrEqual(63);
        }
    }
});

it('rejects invalid activity fields without inventing an archive or reward lifecycle', function (array $changes, string $state) {
    $f = batch7Fixture();
    batch4Rejects(fn () => batch3Insert('vip_activities', batch7Activity($f, $changes)), $state);
})->with([
    [['title' => ' '], '23514'], [['capacity' => -1], '23514'], [['capacity' => null], '23502'], [['capacity' => '1.5'], '22P02'], [['publication_status' => 'Archived'], '23514'], [['publication_status' => ''], '23514'], [['ends_at' => '2026-09-01'], '23514'], [['starts_at' => 'infinity'], '23514'], [['ends_at' => '-infinity'], '23514'], [['created_by' => '00000000-0000-0000-0000-000000000001'], '23503'],
]);

it('preserves optional activity fields duplicate titles and exact timestamp instants', function () {
    $f = batch7Fixture();
    $id = batch3Insert('vip_activities', batch7Activity($f, ['starts_at' => '2026-09-27 03:30:00+13', 'ends_at' => '2026-09-27 03:30:00+13', 'description' => '', 'location' => '', 'capacity' => 0, 'publication_status' => 'Draft']));
    expect(DB::selectOne("SELECT starts_at AT TIME ZONE 'Pacific/Auckland' AS local_time FROM vip_activities WHERE id=?", [$id])->local_time)->toBe('2026-09-27 03:30:00');
    DB::table('vip_activities')->where('id', $id)->update(['publication_status' => 'Published']);
    DB::table('vip_activities')->where('id', $id)->update(['publication_status' => 'Cancelled']);
    expect(DB::table('vip_activities')->count())->toBe(2);
    expect(DB::table('vip_activities')->where('id', $f['activity'])->value('ends_at'))->toBeNull();
    foreach (['travel_day_facts', 'sun_transactions', 'referral_bonus_days'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('rejects invalid registration confirmation bundles and snapshot values', function (array $changes) {
    $f = batch7Fixture();
    batch4Rejects(fn () => batch3Insert('vip_activity_registrations', batch7Registration($f, $changes)));
})->with([
    [['registration_status' => 'Attended']], [['confirmed_at' => null]], [['membership_level_snapshot' => null]], [['membership_level_snapshot' => 'Normal']], [['qualification_source_snapshot' => null]], [['qualification_source_snapshot' => 'current']], [['qualification_rule_version' => null]], [['qualification_rule_version' => ' ']], [['confirmation_operation_key' => null]], [['confirmation_operation_key' => '']], [['confirmation_operation_key' => str_repeat('x', 513)]], [['qualifying_days_snapshot' => null]], [['qualifying_days_snapshot' => 11]], [['qualifying_days_snapshot' => -1]], [['qualification_source_snapshot' => 'manual_grant']], [['registered_at' => 'infinity']], [['confirmed_at' => '-infinity']], [['registration_status' => 'Cancelled', 'membership_level_snapshot' => null]],
]);

it('allows pending snapshots to be captured once then preserves confirmation through cancellation', function () {
    $f = batch7Fixture();
    $pending = ['activity_id' => $f['activity'], 'customer_id' => $f['customer'], 'registration_status' => 'Pending', 'registered_at' => '2026-09-14'];
    $id = batch3Insert('vip_activity_registrations', $pending);
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('manual_grant_id_snapshot'))->toBeNull();
    DB::table('vip_activity_registrations')->where('id', $id)->update(batch7Registration($f));
    $before = batch4Row('vip_activity_registrations', $id);
    foreach (['confirmed_at' => '2026-09-16', 'membership_level_snapshot' => 'Normal', 'qualification_rule_version' => 'v2', 'qualifying_days_snapshot' => 13, 'confirmation_operation_key' => 'replacement', 'registered_at' => '2026-09-13', 'created_at' => '2026-09-13', 'activity_id' => (string) Str::uuid(), 'customer_id' => (string) Str::uuid()] as $field => $value) {
        batch4Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $id)->update([$field => $value]));
    }
    DB::table('vip_activity_registrations')->where('id', $id)->update(['registration_status' => 'Cancelled', 'updated_at' => '2026-09-16']);
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('confirmed_at'))->not->toBeNull();
    batch4Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $id)->delete());
    batch4Rejects(fn () => batch3Insert('vip_activity_registrations', $pending), '23505');
    expect(json_decode($before, true)['membership_level_snapshot'])->toBe('VIP');
});

it('enforces all activity customer and manual grant foreign keys and reverse restrictions', function () {
    $f = batch7Fixture();
    $other = batch7Fixture();
    foreach (['activity_id', 'customer_id', 'manual_grant_id_snapshot'] as $column) {
        batch4Rejects(fn () => batch3Insert('vip_activity_registrations', batch7Registration($f, [$column => '00000000-0000-0000-0000-000000000001'])), '23503');
    }
    $grant = batch4Grant($other);
    batch4Rejects(fn () => batch3Insert('vip_activity_registrations', batch7Registration($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant])), '23503');
    $id = batch3Insert('vip_activity_registrations', batch7Registration($f));
    batch4Rejects(fn () => batch3Insert('vip_activity_registrations', batch7Registration($f)), '23505');
    foreach (['vip_activities' => $f['activity'], 'customers' => $f['customer'], 'operators' => $f['operator']] as $table => $parent) {
        batch7RejectsReferenceChange(fn () => DB::table($table)->where('id', $parent)->delete());
        batch7RejectsReferenceChange(fn () => DB::table($table)->where('id', $parent)->update(['id' => (string) Str::uuid()]));
    }
    expect(DB::table('vip_activity_registrations')->where('id', $id)->exists())->toBeTrue();
});

it('validates manual grants at the original confirmation instant not the current date', function (string $instant, bool $valid) {
    $f = batch7Fixture();
    $grant = batch4Grant($f);
    $row = batch7Registration($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant, 'qualifying_days_snapshot' => null, 'confirmed_at' => $instant]);
    if ($valid) {
        $id = batch3Insert('vip_activity_registrations', $row);
        expect(DB::table('vip_activity_registrations')->where('id', $id)->value('manual_grant_id_snapshot'))->toBe($grant);
    } else {
        batch4Rejects(fn () => batch3Insert('vip_activity_registrations', $row));
    }
})->with([
    ['2026-09-12 12:00:00+00', false], ['2026-09-12 13:00:00+00', true], ['2027-09-12 11:59:59.999999+00', true], ['2027-09-12 12:00:00+00', false],
]);

it('preserves confirmed manual eligibility after revocation and rejects same-transaction invalid capture', function () {
    $f = batch7Fixture();
    $grant = batch4Grant($f);
    $row = batch7Registration($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant, 'qualifying_days_snapshot' => 0]);
    batch4Rejects(function () use ($f, $grant, $row) {
        batch3Insert('vip_activity_registrations', $row);
        DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-09-14', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Correction before confirmation']);
    });
    $id = batch3Insert('vip_activity_registrations', $row);
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-09-16', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Later authorized revocation']);
    DB::table('vip_activity_registrations')->where('id', $id)->update(['updated_at' => '2026-09-17']);
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Confirmed');
    batch4Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant)->delete(), '23514');
});

it('leaves current VIP availability capacity and publication policy to ActivityService', function () {
    $f = batch7Fixture();
    DB::table('vip_activities')->where('id', $f['activity'])->update(['capacity' => 0, 'publication_status' => 'Cancelled']);
    batch3Insert('vip_activity_registrations', batch7Registration($f));
    $second = batch3Insert('customers', ['display_name' => 'Second Guest']);
    batch3Insert('vip_activity_registrations', batch7Registration($f, ['customer_id' => $second]));
    expect(DB::table('vip_activity_registrations')->count())->toBe(2);
    expect(DB::table('membership_history')->count())->toBe(0);
    expect(DB::table('travel_day_facts')->count())->toBe(0);
    expect(DB::table('auth_accounts')->count())->toBe(0);
    // Supplied snapshots do not prove current VIP, real evidence, permission or an available seat.
});

it('rejects malformed notification payload status lease retry and identity contracts', function (array $changes, string $state) {
    $f = batch7Fixture();
    batch4Rejects(fn () => batch3Insert('notifications', batch7Notification($f, $changes)), $state);
})->with([
    [['payload' => '[]'], '23514'], [['payload' => 'null'], '23514'], [['payload' => '"message"'], '23514'], [['payload' => '1'], '23514'], [['delivery_status' => 'Sent'], '23514'], [['attempt_count' => -1], '23514'], [['attempt_count' => '2147483648'], '22003'], [['delivery_status' => 'Processing'], '23514'], [['delivery_status' => 'Delivered'], '23514'], [['delivery_status' => 'Failed'], '23514'], [['delivery_status' => 'Failed', 'last_error' => ' '], '23514'], [['locked_at' => '2026-09-15'], '23514'], [['claim_token' => '00000000-0000-0000-0000-000000000001'], '23514'], [['source_type' => ' '], '23514'], [['source_key' => ''], '23514'], [['notification_type' => ' '], '23514'], [['source_key' => str_repeat('x', 513)], '23514'], [['notification_type' => str_repeat('x', 513)], '23514'], [['created_at' => 'infinity'], '23514'], [['read_at' => 'infinity'], '23514'], [['delivered_at' => '-infinity'], '23514'], [['source_id' => null], '23502'], [['recipient_customer_id' => '00000000-0000-0000-0000-000000000001'], '23503'],
]);

it('rejects partial zero-length reversed and nonfinite Processing leases', function (array $changes) {
    $f = batch7Fixture();
    $row = batch7Notification($f, ['delivery_status' => 'Processing', 'locked_at' => '2026-09-15', 'lease_expires_at' => '2026-09-16', 'claim_token' => (string) Str::uuid(), 'attempt_count' => 1]);
    batch4Rejects(fn () => batch3Insert('notifications', array_replace($row, $changes)));
})->with([
    [['locked_at' => null]], [['lease_expires_at' => null]], [['claim_token' => null]], [['lease_expires_at' => '2026-09-15']], [['lease_expires_at' => '2026-09-14']], [['locked_at' => '-infinity']], [['lease_expires_at' => 'infinity']],
]);

it('deduplicates notification occurrences by source recipient and type and protects event facts', function () {
    $f = batch7Fixture();
    $row = batch7Notification($f);
    $id = batch3Insert('notifications', $row);
    batch4Rejects(fn () => batch3Insert('notifications', $row), '23505');
    batch3Insert('notifications', array_replace($row, ['notification_type' => 'other_type']));
    $customer = batch3Insert('customers', ['display_name' => 'Other recipient']);
    batch3Insert('notifications', array_replace($row, ['recipient_customer_id' => $customer]));
    foreach (['id' => (string) Str::uuid(), 'source_type' => 'OtherSource', 'source_id' => (string) Str::uuid(), 'source_key' => 'retry-new-key', 'recipient_customer_id' => $customer, 'notification_type' => 'replacement', 'payload' => '{"changed":true}', 'created_at' => '2026-09-01'] as $field => $value) {
        batch4Rejects(fn () => DB::table('notifications')->where('id', $id)->update([$field => $value]));
    }
    batch4Rejects(fn () => DB::table('notifications')->where('id', $id)->delete());
    batch7RejectsReferenceChange(fn () => DB::table('customers')->where('id', $customer)->delete());
    batch4Rejects(fn () => DB::table('customers')->where('id', $customer)->update(['id' => (string) Str::uuid()]), '23001');
    expect(DB::table('notifications')->count())->toBe(3);
});

it('allows independent read state failed delivery retries and token-conditional acknowledgement', function () {
    $f = batch7Fixture();
    $id = batch3Insert('notifications', batch7Notification($f));
    DB::table('notifications')->where('id', $id)->update(['read_at' => '2026-09-15']);
    $token = (string) Str::uuid();
    DB::table('notifications')->where('id', $id)->update(batch7Lease($token));
    DB::table('notifications')->where('id', $id)->where('claim_token', $token)->update(['delivery_status' => 'Failed', 'last_error' => 'Transport timeout', 'locked_at' => null, 'lease_expires_at' => null, 'claim_token' => null]);
    $newToken = (string) Str::uuid();
    DB::table('notifications')->where('id', $id)->update(batch7Lease($newToken));
    expect(DB::table('notifications')->where('id', $id)->where('claim_token', $token)->update(batch7Acknowledgement()))->toBe(0);
    expect(DB::table('notifications')->where('id', $id)->where('claim_token', $newToken)->update(batch7Acknowledgement()))->toBe(1);
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(2);
    expect(DB::table('notifications')->where('id', $id)->value('read_at'))->not->toBeNull();
    expect(DB::table('jobs')->count())->toBe(0);
});

it('commits or rolls back domain activity and outbox facts atomically without queue duplication', function () {
    $f = batch7Fixture();
    try {
        DB::transaction(function () use ($f) {
            $registration = batch3Insert('vip_activity_registrations', batch7Registration($f));
            batch3Insert('notifications', batch7Notification($f, ['source_id' => $registration]));
            throw new RuntimeException('Simulated failure before domain commit');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Simulated failure before domain commit');
    }
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
    expect(DB::table('notifications')->count())->toBe(0);
    DB::transaction(function () use ($f) {
        $registration = batch3Insert('vip_activity_registrations', batch7Registration($f));
        batch3Insert('notifications', batch7Notification($f, ['source_id' => $registration]));
    });
    expect(DB::table('vip_activity_registrations')->count())->toBe(1);
    expect(DB::table('notifications')->count())->toBe(1);
    expect(DB::table('jobs')->count())->toBe(0);
});

it('does not validate polymorphic source existence dispatch schedule or external provider success', function () {
    $f = batch7Fixture();
    $id = batch3Insert('notifications', batch7Notification($f, ['source_type' => 'ProducerValidatedSource', 'notification_type' => 'producer_defined_type', 'payload' => '{}']));
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(0);
    // Conditional token/lease checks, retry timing, attempt increments, channel enablement and delivery proof belong to the adapter.
    DB::table('notifications')->where('id', $id)->update(['delivery_status' => 'Delivered', 'delivered_at' => '2026-09-15']);
    expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(0);
    foreach (['jobs', 'failed_jobs', 'sun_transactions', 'travel_day_facts', 'system_settings'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('serializes registration with Customer and activity locks and outbox claims with row locks', function () {
    $f = batch7Fixture();
    config(['database.connections.batch7_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('batch7_writer');
    $writer->statement("SET lock_timeout = '150ms'");
    foreach (['customers' => $f['customer'], 'vip_activities' => $f['activity']] as $table => $id) {
        DB::beginTransaction();
        try {
            DB::table($table)->where('id', $id)->lockForUpdate()->first();
            try {
                $writer->table('vip_activity_registrations')->insert(['id' => (string) Str::uuid()] + batch7Registration($f));
                test()->fail('Registration bypassed required row lock.');
            } catch (QueryException $e) {
                expect($e->errorInfo[0])->toBe('55P03');
            }
        } finally {
            DB::rollBack();
        }
    }
    $id = batch3Insert('notifications', batch7Notification($f));
    DB::beginTransaction();
    try {
        DB::table('notifications')->where('id', $id)->lockForUpdate()->first();
        expect($writer->select("SELECT id FROM notifications WHERE delivery_status='Pending' ORDER BY created_at,id FOR UPDATE SKIP LOCKED"))->toBe([]);
        try {
            $writer->table('notifications')->where('id', $id)->update(batch7Lease((string) Str::uuid()));
            test()->fail('Claim bypassed locked outbox row.');
        } catch (QueryException $e) {
            expect($e->errorInfo[0])->toBe('55P03');
        }
    } finally {
        DB::rollBack();
        DB::purge('batch7_writer');
    }
});

it('reclaims an expired lease and rejects stale acknowledgement on independent connections', function () {
    $f = batch7Fixture();
    $oldToken = (string) Str::uuid();
    $id = batch3Insert('notifications', batch7Notification($f, ['delivery_status' => 'Processing', 'locked_at' => '2026-09-15', 'lease_expires_at' => '2026-09-15 00:05:00+00', 'claim_token' => $oldToken, 'attempt_count' => 1]));
    config(['database.connections.batch7_recovery' => config('database.connections.pgsql')]);
    $recovery = DB::connection('batch7_recovery');
    $newToken = (string) Str::uuid();
    try {
        $recovery->transaction(function () use ($recovery, $id, $newToken) {
            $row = $recovery->table('notifications')->where('id', $id)->where('delivery_status', 'Processing')->where('lease_expires_at', '<=', '2026-09-15 00:06:00+00')->lockForUpdate()->first();
            expect($row)->not->toBeNull();
            $recovery->table('notifications')->where('id', $id)->where('claim_token', $row->claim_token)->update(batch7Lease($newToken, ['locked_at' => '2026-09-15 00:06:00+00', 'lease_expires_at' => '2026-09-15 00:11:00+00']));
        });
        expect(DB::table('notifications')->where('id', $id)->where('delivery_status', 'Processing')->where('claim_token', $oldToken)->update(batch7Acknowledgement()))->toBe(0);
        expect($recovery->table('notifications')->where('id', $id)->where('delivery_status', 'Processing')->where('claim_token', $newToken)->update(batch7Acknowledgement()))->toBe(1);
        expect(DB::table('notifications')->where('id', $id)->value('attempt_count'))->toBe(2);
    } finally {
        DB::purge('batch7_recovery');
    }
});

it('allows an unconfirmed manual reference then checks grant timing at confirmation', function () {
    $f = batch7Fixture();
    $grant = batch4Grant($f);
    $id = batch3Insert('vip_activity_registrations', ['activity_id' => $f['activity'], 'customer_id' => $f['customer'], 'registration_status' => 'Pending', 'registered_at' => '2026-09-14', 'qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant]);
    $row = batch7Registration($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant, 'qualifying_days_snapshot' => null]);
    batch4Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $id)->update(array_replace($row, ['confirmed_at' => '2027-09-12 12:00:00+00'])));
    DB::table('vip_activity_registrations')->where('id', $id)->update($row);
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Confirmed');
});

it('preserves a rolling confirmation after later membership downgrade without producing travel or rewards', function () {
    $f = batch7Fixture();
    $id = batch3Insert('vip_activity_registrations', batch7Registration($f));
    batch3Insert('membership_history', batch4History($f, ['old_level' => 'VIP', 'new_level' => 'Normal', 'actual_travel_days' => 11, 'qualifying_days' => 11, 'rolling_level' => 'Normal']));
    DB::table('vip_activity_registrations')->where('id', $id)->update(['updated_at' => '2026-09-28']);
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('membership_level_snapshot'))->toBe('VIP');
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Confirmed');
    expect(DB::table('sun_transactions')->count())->toBe(0);
    expect(DB::table('travel_day_facts')->count())->toBe(0);
});

it('runs deferred grant capture validation on actual COMMIT', function () {
    $f = batch7Fixture();
    $grant = batch4Grant($f);
    DB::beginTransaction();
    $id = batch3Insert('vip_activity_registrations', batch7Registration($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant]));
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-09-14', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Same-transaction capture conflict']);
    try {
        DB::commit();
        test()->fail('Invalid capture committed.');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe('23514');
    } finally {
        DB::disconnect();
        DB::reconnect();
    }
    expect(DB::table('vip_activity_registrations')->where('id', $id)->exists())->toBeFalse();
    expect(DB::table('manual_vip_grants')->where('id', $grant)->value('revoked_at'))->toBeNull();
});
