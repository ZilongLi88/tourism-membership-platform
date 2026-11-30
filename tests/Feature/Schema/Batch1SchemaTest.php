<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch1');

// Retain exact Batch 0–1 prefix assertions as later batches are introduced.
function batch1MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(
        fn ($path) => 'database/migrations/'.basename($path),
        glob(database_path('migrations/2026_09_12_*.php')),
    )], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Schema tests require the isolated tourism_platform_test database.');
    }
    $this->artisan('migrate:fresh', batch1MigrationOptions())->assertExitCode(0);
});

function batch1Customer(array $overrides = []): string
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(array_replace(['id' => $id, 'display_name' => 'Test customer'], $overrides));

    return $id;
}

function batch1Operator(array $overrides = []): string
{
    $id = (string) Str::uuid();
    DB::table('operators')->insert(array_replace(['id' => $id, 'display_name' => 'Test operator', 'role_reference' => 'Admin'], $overrides));

    return $id;
}

function batch1Grant(string $customer, string $operator, array $overrides = []): array
{
    return array_replace([
        'id' => (string) Str::uuid(), 'customer_id' => $customer, 'granted_by' => $operator,
        'granted_at' => '2024-02-29 10:00:00+13', 'effective_from' => '2024-02-29 00:00:00+13',
        'expires_at' => '2025-02-28 00:00:00+13', 'reason' => 'Verified historical authorization',
        'source_key' => 'grant:'.Str::uuid(),
    ], $overrides);
}

function batch1Setting(string $operator, array $overrides = []): array
{
    return array_replace([
        'id' => (string) Str::uuid(), 'setting_key' => 'sun_nzd_value', 'version' => 1,
        'value_type' => 'decimal', 'value' => '1.00', 'effective_from' => '2026-09-12 00:00:00+12',
        'changed_by' => $operator, 'changed_at' => '2026-09-12 00:00:00+12', 'reason' => 'Initial version',
    ], $overrides);
}

function batch1Audit(array $overrides = []): array
{
    return array_replace([
        'id' => (string) Str::uuid(), 'entity_type' => 'customers', 'entity_id' => (string) Str::uuid(),
        'action' => 'test', 'actor_kind' => 'System', 'performed_at' => '2026-09-12 01:00:00+00',
        'reason' => 'Test evidence', 'operation_key' => 'test:operation',
    ], $overrides);
}

function batch1Rejects(Closure $write, string $state = '23514'): void
{
    // Each expected error is isolated; PostgreSQL must not be left in an aborted transaction.
    try {
        DB::transaction($write);
        test()->fail('Invalid schema write was accepted.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0])->toBe($state);
    }
}

it('creates exactly five of the frozen 23 business entities and rebuilds the full prefix', function () {
    $business = ['audit_logs', 'customers', 'manual_vip_grants', 'operators', 'system_settings'];
    $expected = ['audit_logs', 'cache', 'cache_locks', 'customers', 'failed_jobs', 'jobs', 'manual_vip_grants', 'migrations', 'operators', 'password_reset_tokens', 'system_settings'];
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    expect($tables())->toBe($expected);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_diff($business, $matches[1]))->toBe([]);
    expect(DB::table('migrations')->count())->toBe(11);
    $this->artisan('migrate', batch1MigrationOptions())->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(11);
    $this->artisan('migrate:rollback', batch1MigrationOptions(['--step' => 6]))->assertExitCode(0);
    expect($tables())->toBe(['cache', 'cache_locks', 'failed_jobs', 'jobs', 'migrations', 'password_reset_tokens']);
    expect(DB::selectOne("SELECT to_regprocedure('public.guard_manual_vip_grants()') AS name")->name)->toBeNull();
    $this->artisan('migrate', batch1MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    $this->artisan('migrate:reset', batch1MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch1MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    $this->artisan('migrate:fresh', batch1MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    foreach (['auth_accounts', 'sessions', 'booking_participants', 'membership_history'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
});

it('preserves all 56 column types, nullability and defaults', function () {
    $expected = require base_path('tests/Fixtures/Batch1Columns.php');
    foreach ($expected as $table => $columns) {
        $actual = DB::select('SELECT attname, format_type(atttypid, atttypmod) AS type, attnotnull
            FROM pg_attribute WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum', ["public.$table"]);
        expect(collect($actual)->mapWithKeys(fn ($c) => [$c->attname => $c->type.($c->attnotnull ? '' : '?')])->all())->toBe($columns);
    }
    $defaults = DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', array_keys($expected))
        ->whereNotNull('column_default')->get();
    expect($defaults->map(fn ($c) => $c->table_name.'.'.$c->column_name)->sort()->values()->all())
        ->toBe(['customers.created_at', 'customers.updated_at', 'operators.created_at', 'operators.updated_at']);
    foreach ($defaults as $column) {
        expect(strtolower($column->column_default))->toBeIn(['current_timestamp', 'now()']);
    }
});

it('installs restrictive FKs, composite uniques and only the approved indexes', function () {
    $tables = ['customers', 'operators', 'audit_logs', 'system_settings', 'manual_vip_grants'];
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', $tables)->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe([
        'ix_audit_operation', 'ix_audit_target', 'ix_manual_vip_customer_start', 'ix_manual_vip_expiry',
        'pk_audit_logs', 'pk_customers', 'pk_manual_vip_grants', 'pk_operators', 'pk_system_settings',
        'uq_manual_vip_grants_owner', 'uq_manual_vip_grants_source_key', 'uq_setting_effective', 'uq_setting_version',
    ]);
    expect($indexes['ix_audit_target'])->toContain('(entity_type, entity_id, performed_at DESC, id)');
    expect($indexes['ix_manual_vip_customer_start'])->toContain('(customer_id, effective_from DESC)', 'WHERE (revoked_at IS NULL)');
    expect($indexes['ix_manual_vip_expiry'])->toContain('(expires_at, customer_id)', 'WHERE (revoked_at IS NULL)');
    expect($indexes['uq_manual_vip_grants_owner'])->toContain('UNIQUE', '(id, customer_id)');
    expect($indexes['uq_setting_effective'])->toContain('(setting_key, effective_from)');
    expect($indexes['uq_setting_version'])->toContain('(setting_key, version)');
    $fks = collect(DB::select("SELECT conname, confdeltype, confupdtype, confmatchtype, condeferrable, convalidated,
        pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND contype = 'f'"));
    expect($fks)->toHaveCount(7);
    foreach ($fks as $fk) {
        expect([$fk->confdeltype, $fk->confupdtype, $fk->confmatchtype, $fk->condeferrable, $fk->convalidated])->toBe(['r', 'r', 's', false, true]);
        expect($fk->definition)->not->toContain('booking_participants');
    }
    expect($fks->pluck('conname')->all())->toContain('fk_customers_first_qualifying_verified_by');
    expect(DB::selectOne("SELECT count(*) AS n FROM pg_trigger WHERE NOT tgisinternal AND tgrelid IN
        ('customers'::regclass, 'audit_logs'::regclass, 'system_settings'::regclass, 'manual_vip_grants'::regclass)")->n)->toBe(4);
});

it('preserves Guest identity and shared contacts without invented nullable uniqueness', function () {
    $first = batch1Customer(['email' => 'shared@example.test', 'phone' => '123']);
    batch1Customer(['email' => 'shared@example.test', 'phone' => '123']);
    batch1Customer();
    batch1Customer();
    batch1Operator();
    batch1Operator();
    batch1Operator(['customer_id' => $first]);
    batch1Operator(['customer_id' => $first]);
    expect(DB::table('customers')->count())->toBe(4);
    expect(DB::table('operators')->count())->toBe(4);
    DB::table('customers')->where('id', $first)->update(['registered_at' => '2026-09-12 12:00:00+12', 'member_status' => 'Active', 'registration_source' => 'verified']);
    expect(DB::table('customers')->where('id', $first)->value('member_status'))->toBe('Active');
});

it('rejects contradictory customer evidence including NULL-dependent checks', function (array $overrides) {
    batch1Rejects(fn () => batch1Customer($overrides));
})->with([
    [['display_name' => '  ']], [['registered_at' => '2026-09-12']], [['member_status' => 'Active']],
    [['registered_at' => '2026-09-12', 'member_status' => 'Active']],
    [['registered_at' => '2026-09-12', 'member_status' => 'Active', 'registration_source' => ' ']],
    [['first_qualifying_state' => 'FirstConfirmed']], [['first_qualifying_state' => 'Invalid']],
    [['first_qualifying_completed_on' => '2026-09-12']],
    [['first_qualifying_state' => 'NoneConfirmed', 'first_qualifying_participant_id' => '00000000-0000-0000-0000-000000000001']],
    [['first_qualifying_verified_at' => '2026-09-12']], [['created_at' => 'infinity']],
]);

it('accepts date-only first history and validates Auckland instants on insert and update', function () {
    $operator = batch1Operator();
    $customer = batch1Customer(['first_qualifying_state' => 'FirstConfirmed', 'first_qualifying_completed_on' => '2026-09-13',
        'first_qualifying_source_reference' => 'verified history', 'first_qualifying_verified_by' => $operator, 'first_qualifying_verified_at' => '2026-09-14']);
    expect(DB::table('customers')->where('id', $customer)->value('first_qualifying_participant_id'))->toBeNull();
    DB::statement("SET TIME ZONE 'America/New_York'");
    DB::table('customers')->where('id', $customer)->update(['first_qualifying_completed_at' => '2026-09-12 13:00:00+00']);
    batch1Rejects(fn () => DB::table('customers')->where('id', $customer)->update(['first_qualifying_completed_at' => '2026-09-12 01:00:00+00']));
    batch1Rejects(fn () => DB::table('customers')->where('id', $customer)->update(['first_qualifying_completed_on' => null]));
    DB::statement("SET TIME ZONE 'UTC'");
});

it('enforces every FK for insert, reassignment, parent deletion and parent key updates', function (string $table, string $column, string $parent) {
    $customer = batch1Customer();
    $operator = batch1Operator();
    $row = match ($table) {
        'customers' => ['id' => (string) Str::uuid(), 'display_name' => 'Verified', 'first_qualifying_verified_at' => '2026-09-12'],
        'operators' => ['id' => (string) Str::uuid(), 'display_name' => 'Admin', 'role_reference' => 'Admin'],
        'audit_logs' => batch1Audit(['actor_kind' => 'Operator']),
        'system_settings' => batch1Setting($operator),
        'manual_vip_grants' => batch1Grant($customer, $operator, $column === 'revoked_by' ? ['revoked_at' => '2024-03-01', 'revocation_reason' => 'Verified revocation'] : []),
    };
    $id = $parent === 'customers' ? $customer : $operator;
    $row[$column] = (string) Str::uuid();
    batch1Rejects(fn () => DB::table($table)->insert($row), '23503');
    $row[$column] = $id;
    DB::table($table)->insert($row);
    batch1Rejects(fn () => DB::table($parent)->where('id', $id)->delete(), '23001');
    batch1Rejects(fn () => DB::table($parent)->where('id', $id)->update(['id' => (string) Str::uuid()]), '23001');
    $state = in_array($table, ['audit_logs', 'system_settings', 'manual_vip_grants']) ? '23514' : '23503';
    batch1Rejects(fn () => DB::table($table)->where('id', $row['id'])->update([$column => (string) Str::uuid()]), $state);
})->with([
    ['operators', 'customer_id', 'customers'], ['customers', 'first_qualifying_verified_by', 'operators'],
    ['audit_logs', 'performed_by', 'operators'], ['system_settings', 'changed_by', 'operators'],
    ['manual_vip_grants', 'customer_id', 'customers'], ['manual_vip_grants', 'granted_by', 'operators'], ['manual_vip_grants', 'revoked_by', 'operators'],
]);

it('checks audit actors, JSON objects, operation bounds and append-only protection', function () {
    $operator = batch1Operator();
    foreach ([['actor_kind' => 'Operator'], ['performed_by' => $operator], ['before_values' => '[]'], ['after_values' => 'null'],
        ['after_values' => '"text"'], ['reason' => ' '], ['performed_at' => '-infinity'], ['operation_key' => str_repeat('界', 171)]] as $bad) {
        batch1Rejects(fn () => DB::table('audit_logs')->insert(batch1Audit($bad)));
    }
    $row = batch1Audit(['actor_kind' => 'Operator', 'performed_by' => $operator, 'before_values' => '{}', 'after_values' => '{"field":"value"}']);
    DB::table('audit_logs')->insert($row);
    DB::table('audit_logs')->insert(batch1Audit()); // Operation keys are deliberately not unique.
    batch1Rejects(fn () => DB::table('audit_logs')->where('id', $row['id'])->update(['reason' => 'rewritten']));
    batch1Rejects(fn () => DB::table('audit_logs')->where('id', $row['id'])->delete());
});

it('preserves immutable setting versions and rejects ambiguous version or effective keys', function () {
    $operator = batch1Operator();
    $row = batch1Setting($operator);
    DB::table('system_settings')->insert($row);
    batch1Rejects(fn () => DB::table('system_settings')->insert(batch1Setting($operator, ['effective_from' => '2026-10-01'])), '23505');
    batch1Rejects(fn () => DB::table('system_settings')->insert(batch1Setting($operator, ['version' => 2])), '23505');
    DB::table('system_settings')->insert(batch1Setting($operator, ['version' => 2, 'effective_from' => '2026-10-01', 'value' => '0.50']));
    foreach ([['version' => 0], ['value_type' => 'json'], ['value' => ' '], ['effective_from' => 'infinity'], ['setting_key' => str_repeat('x', 513)]] as $bad) {
        batch1Rejects(fn () => DB::table('system_settings')->insert(batch1Setting($operator, $bad)));
    }
    batch1Rejects(fn () => DB::table('system_settings')->where('id', $row['id'])->update(['value' => '0.25']));
    batch1Rejects(fn () => DB::table('system_settings')->where('id', $row['id'])->delete());
});

it('validates grant calendar endpoints across leap years month ends and DST', function (string $start, string $expiry) {
    $grant = batch1Grant(batch1Customer(), batch1Operator(), ['effective_from' => $start, 'expires_at' => $expiry]);
    DB::table('manual_vip_grants')->insert($grant);
    expect(DB::table('manual_vip_grants')->count())->toBe(1);
})->with([
    ['2024-02-29 00:00:00+13', '2025-02-28 00:00:00+13'],
    ['2023-02-28 00:00:00+13', '2024-02-28 00:00:00+13'],
    ['2026-01-31 00:00:00+13', '2027-01-31 00:00:00+13'],
    ['2024-09-29 00:00:00+12', '2025-09-29 00:00:00+13'],
]);

it('rejects invalid grants and protects original and revocation evidence', function () {
    $customer = batch1Customer();
    $operator = batch1Operator();
    foreach ([['effective_from' => '2024-02-29 01:00:00+13'], ['expires_at' => '2025-03-01 00:00:00+13'],
        ['expires_at' => '2025-02-28 01:00:00+13'], ['expires_at' => 'infinity'], ['granted_at' => 'infinity'],
        ['revoked_at' => '2024-03-01'], ['revoked_by' => $operator], ['revocation_reason' => 'reason'],
        ['reason' => ' '], ['source_key' => str_repeat('x', 513)]] as $bad) {
        batch1Rejects(fn () => DB::table('manual_vip_grants')->insert(batch1Grant($customer, $operator, $bad)));
    }
    $grant = batch1Grant($customer, $operator);
    DB::table('manual_vip_grants')->insert($grant);
    batch1Rejects(fn () => DB::table('manual_vip_grants')->insert(batch1Grant($customer, $operator, ['source_key' => $grant['source_key']])), '23505');
    batch1Rejects(fn () => DB::table('manual_vip_grants')->insert(batch1Grant($customer, $operator, ['id' => $grant['id']])), '23505');
    DB::table('manual_vip_grants')->insert(batch1Grant($customer, $operator)); // No invented Customer uniqueness/overlap restriction.
    batch1Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant['id'])->update(['reason' => 'rewrite']));
    batch1Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant['id'])->delete());
    DB::table('manual_vip_grants')->where('id', $grant['id'])->update(['revoked_at' => '2024-03-01', 'revoked_by' => $operator, 'revocation_reason' => 'Approved evidence']);
    batch1Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant['id'])->update(['revoked_at' => null, 'revoked_by' => null, 'revocation_reason' => null]));
});
