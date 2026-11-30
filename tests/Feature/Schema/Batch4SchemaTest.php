<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch4');

function batch4MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(
        fn ($path) => 'database/migrations/'.basename($path),
        array_merge(glob(database_path('migrations/2026_09_12_*.php')), glob(database_path('migrations/2026_09_13_0000*.php')), glob(database_path('migrations/2026_09_13_0100*.php')), glob(database_path('migrations/2026_09_13_0200*.php'))),
    )], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Batch 4 requires the isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', batch4MigrationOptions())->assertExitCode(0);
});

function batch4Fact(array $f, array $overrides = []): array
{
    return array_replace(['customer_id' => $f['customer'], 'travel_date' => '2026-09-27', 'participant_id' => $f['participant'],
        'source_type' => 'system_trip', 'source_reference' => 'trip:'.$f['participant'], 'source_key' => (string) Str::uuid(),
        'verified_by' => $f['operator'], 'verified_at' => '2026-09-28', 'validity_status' => 'Valid'], $overrides);
}

function batch4History(array $f, array $overrides = []): array
{
    return array_replace(['customer_id' => $f['customer'], 'change_type' => 'level', 'old_level' => 'Normal', 'new_level' => 'VIP',
        'effective_at' => '2026-09-28', 'evaluated_on' => '2026-09-28', 'evaluated_at' => '2026-09-28',
        'window_start_date' => '2025-09-28', 'window_end_date' => '2026-09-28', 'actual_travel_days' => 12,
        'referral_bonus_days' => 0, 'qualifying_days' => 12, 'rolling_level' => 'VIP', 'qualification_source' => 'rolling',
        'rule_version' => 'v1', 'boundary_rule_version' => 'auckland-v1', 'source_reference' => 'evaluation',
        'reason' => 'Reevaluation', 'operation_key' => (string) Str::uuid()], $overrides);
}

function batch4Rejects(Closure $write, string $state = '23514'): void
{
    try {
        DB::transaction(function () use ($write) {
            $write();
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
        test()->fail('Invalid write was accepted.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0])->toBe($state);
    }
}

function batch4Row(string $table, string $id): string
{
    // Test-owned table names; database JSON gives canonical UTC before/after values.
    return DB::selectOne("SELECT to_jsonb(t)::text AS data FROM public.$table t WHERE id = ?", [$id])->data;
}

function batch4Audit(string $table, string $id, string $before, string $after, string $operator): string
{
    return batch3Insert('audit_logs', ['entity_type' => $table, 'entity_id' => $id, 'action' => 'correct_evidence',
        'before_values' => $before, 'after_values' => $after, 'performed_by' => $operator, 'actor_kind' => 'Operator',
        'performed_at' => '2026-10-01', 'reason' => 'Verified corrected evidence', 'operation_key' => (string) Str::uuid()]);
}

function batch4Correct(string $table, string $id, array $changes, string $operator): void
{
    DB::transaction(function () use ($table, $id, $changes, $operator) {
        $before = batch4Row($table, $id);
        DB::table($table)->where('id', $id)->update($changes);
        batch4Audit($table, $id, $before, batch4Row($table, $id), $operator);
    });
}

function batch4Grant(array $f, array $overrides = []): string
{
    return batch3Insert('manual_vip_grants', array_replace(['customer_id' => $f['customer'], 'granted_by' => $f['operator'],
        'granted_at' => '2026-09-12 13:00:00+00', 'effective_from' => '2026-09-12 12:00:00+00',
        'expires_at' => '2027-09-12 12:00:00+00', 'reason' => 'Approved', 'source_key' => (string) Str::uuid()], $overrides));
}

it('migrates the exact Batch 4 prefix cleanly and reverses all added guards and tables', function () {
    $f = batch3Fixture();
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    $expected = ['audit_logs', 'auth_accounts', 'booking_participants', 'bookings', 'cache', 'cache_locks', 'customers', 'departures', 'failed_jobs', 'jobs', 'manual_vip_grants', 'membership_history', 'migrations', 'operators', 'password_reset_tokens', 'sessions', 'system_settings', 'tours', 'travel_day_facts'];
    expect($tables())->toBe($expected);
    expect(DB::table('migrations')->count())->toBe(21);
    $this->artisan('migrate:rollback', batch4MigrationOptions(['--step' => 3]))->assertExitCode(0);
    expect(Schema::hasTable('travel_day_facts'))->toBeFalse();
    expect(DB::table('booking_participants')->where('id', $f['participant'])->exists())->toBeTrue();
    foreach (['stamp_travel_correction_audit', 'validate_membership_grant_snapshot', 'guard_participant_membership_snapshot', 'guard_travel_fact_provenance', 'require_travel_correction_audit', 'guard_membership_history_immutable'] as $function) {
        expect(DB::selectOne('SELECT to_regprocedure(?) AS name', ['public.'.$function.'()'])->name)->toBeNull();
    }
    $this->artisan('migrate', batch4MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate', batch4MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    $this->artisan('migrate:reset', batch4MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch4MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:fresh', batch4MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_intersect($tables(), $matches[1]))->toHaveCount(11);
});

it('preserves all forty frozen columns and the exact catalog key and index contracts', function () {
    $schema = file_get_contents(base_path('tests/Fixtures/Contracts/physical-columns.md'));
    foreach (['travel_day_facts' => 15, 'membership_history' => 25] as $table => $count) {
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
            } else {
                expect($actual[$i]->default_value)->toBeNull();
            }
        }
    }
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', ['membership_history', 'travel_day_facts'])->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe(['ix_membership_history_customer_time', 'ix_membership_history_grant', 'ix_travel_customer_valid_date', 'ix_travel_valid_date', 'pk_membership_history', 'pk_travel_day_facts', 'uq_membership_history_operation', 'uq_travel_day_facts_source_key', 'uq_travel_participant_date']);
    expect($indexes['ix_membership_history_grant'])->toContain('WHERE (manual_grant_id IS NOT NULL)');
    expect($indexes['ix_membership_history_customer_time'])->toContain('(customer_id, effective_at DESC, id)');
    foreach (['ix_travel_customer_valid_date', 'ix_travel_valid_date'] as $index) {
        expect($indexes[$index])->toContain("WHERE (validity_status = 'Valid'::text)");
    }
    $fks = DB::select("SELECT conname, confdeltype, confupdtype, confmatchtype, convalidated, condeferrable, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype='f' AND conrelid IN ('travel_day_facts'::regclass,'membership_history'::regclass)");
    expect($fks)->toHaveCount(6);
    foreach ($fks as $fk) {
        expect($fk->confdeltype)->toBe('r');
        expect($fk->confupdtype)->toBe('r');
        expect($fk->confmatchtype)->toBe('s');
        expect($fk->convalidated)->toBeTrue();
        expect($fk->condeferrable)->toBeFalse();
    }
    $definitions = collect($fks)->pluck('definition', 'conname');
    expect($definitions['fk_travel_day_facts_participant_owner'])->toContain('FOREIGN KEY (participant_id, customer_id) REFERENCES booking_participants(id, customer_id)');
    expect($definitions['fk_membership_history_grant_owner'])->toContain('FOREIGN KEY (manual_grant_id, customer_id) REFERENCES manual_vip_grants(id, customer_id)');
    $deferred = DB::select("SELECT tgname, tgdeferrable, tginitdeferred FROM pg_trigger WHERE tgname IN ('ct_customers_first_evidence_audit','ct_participants_completion_audit','ct_travel_facts_correction_audit')");
    expect($deferred)->toHaveCount(3);
    foreach ($deferred as $trigger) {
        expect($trigger->tgdeferrable)->toBeTrue();
        expect($trigger->tginitdeferred)->toBeTrue();
    }
});

it('enforces canonical participant date uniqueness even after invalidation and permits independent same-day evidence', function () {
    $f = batch3Fixture();
    $row = batch4Fact($f);
    $id = batch3Insert('travel_day_facts', $row);
    batch4Rejects(fn () => batch3Insert('travel_day_facts', array_replace($row, ['source_key' => 'another'])), '23505');
    batch4Rejects(fn () => batch3Insert('travel_day_facts', array_replace($row, ['travel_date' => '2026-09-26'])), '23505');
    batch4Correct('travel_day_facts', $id, ['validity_status' => 'Invalid', 'correction_reference' => 'review:1'], $f['operator']);
    batch4Rejects(fn () => batch3Insert('travel_day_facts', array_replace($row, ['source_key' => 'replacement'])), '23505');
    foreach (range(1, 2) as $i) {
        batch3Insert('travel_day_facts', batch4Fact($f, ['participant_id' => null, 'source_type' => 'historical_import', 'imported_at' => '2026-09-30', 'evidence_note' => 'Independent original evidence']));
    }
    expect(DB::table('travel_day_facts')->count())->toBe(3);
    expect(DB::table('travel_day_facts')->where('validity_status', 'Valid')->distinct()->count('travel_date'))->toBe(1);
});

it('rejects wrong composite owners and dangling FK targets while preserving nullable historical links', function () {
    $f = batch3Fixture();
    $other = batch3Insert('customers', ['display_name' => 'Other']);
    foreach (['customer_id', 'participant_id', 'verified_by'] as $column) {
        batch4Rejects(fn () => batch3Insert('travel_day_facts', batch4Fact($f, [$column => (string) Str::uuid()])), '23503');
    }
    batch4Rejects(fn () => batch3Insert('travel_day_facts', batch4Fact($f, ['customer_id' => $other])), '23503');
    $grant = batch4Grant($f);
    batch4Rejects(fn () => batch3Insert('membership_history', batch4History($f, ['customer_id' => $other, 'manual_grant_id' => $grant, 'qualification_source' => 'manual_grant'])), '23503');
    foreach (['customer_id', 'changed_by'] as $column) {
        batch4Rejects(fn () => batch3Insert('membership_history', batch4History($f, [$column => (string) Str::uuid()])), '23503');
    }
    batch4Rejects(fn () => batch3Insert('membership_history', batch4History($f, ['manual_grant_id' => (string) Str::uuid(), 'qualification_source' => 'manual_grant'])), '23503');
    batch3Insert('travel_day_facts', batch4Fact($f, ['participant_id' => null, 'evidence_note' => 'Missing system link requires review']));
    batch3Insert('membership_history', ['customer_id' => $f['customer'], 'change_type' => 'registration_status', 'new_member_status' => 'Active', 'effective_at' => '2026-09-28', 'reason' => 'Registration', 'operation_key' => 'registration']);
    expect(DB::table('auth_accounts')->count())->toBe(0);
});

it('rejects missing and invalid travel evidence', function (array $change) {
    $f = batch3Fixture();
    batch4Rejects(fn () => batch3Insert('travel_day_facts', batch4Fact($f, $change)));
})->with([
    [['source_type' => 'guessed']], [['validity_status' => 'Pending']], [['source_reference' => ' ']], [['source_key' => '']],
    [['source_key' => str_repeat('x', 513)]], [['correction_reference' => ' ']], [['travel_date' => 'infinity']],
    [['verified_at' => 'infinity']], [['imported_at' => '-infinity']], [['created_at' => 'infinity']],
    [['source_type' => 'historical_import', 'source_note' => 'Original import']],
    [['source_type' => 'historical_import', 'imported_at' => '2026-09-30']],
    [['source_type' => 'manual_verified_history']], [['participant_id' => null]],
    [['participant_id' => null, 'evidence_note' => ' ']],
]);

it('rejects invalid membership snapshot bundles counts and codes', function (array $change) {
    $f = batch3Fixture();
    batch4Rejects(fn () => batch3Insert('membership_history', batch4History($f, $change)));
})->with([
    [['change_type' => 'renewal']], [['old_member_status' => 'Guest']], [['new_member_status' => 'Guest']],
    [['old_level' => 'Gold']], [['new_level' => 'Gold']], [['rolling_level' => 'Gold']], [['qualification_source' => 'gift']],
    [['evaluated_on' => null]], [['evaluated_at' => null]], [['window_start_date' => null]], [['window_end_date' => null]],
    [['actual_travel_days' => null]], [['referral_bonus_days' => null]], [['qualifying_days' => null]], [['rolling_level' => null]],
    [['new_level' => null]], [['source_reference' => null]], [['qualification_source' => null]], [['rule_version' => null]], [['boundary_rule_version' => null]],
    [['window_start_date' => '2026-09-29']], [['actual_travel_days' => -1]], [['referral_bonus_days' => -1]], [['qualifying_days' => -1]],
    [['qualifying_days' => 13]], [['rolling_level' => 'Normal', 'new_level' => 'Normal']], [['new_level' => 'Normal']],
    [['qualification_source' => 'manual_grant']], [['reason' => '']], [['rule_version' => ' ']], [['boundary_rule_version' => ' ']],
    [['source_reference' => ' ']], [['operation_key' => str_repeat('x', 513)]], [['operation_key' => ' ']],
    [['change_type' => 'registration_status', 'new_member_status' => null]],
    [['effective_at' => 'infinity']], [['recorded_at' => 'infinity']], [['evaluated_at' => 'infinity']], [['evaluated_on' => 'infinity']],
    [['window_start_date' => '-infinity']], [['window_end_date' => 'infinity']],
    [['actual_travel_days' => 2147483647, 'referral_bonus_days' => 2147483647, 'qualifying_days' => 2147483647]],
]);

it('keeps history append-only and idempotent while allowing source-only changes at an overlapping effective instant', function () {
    $f = batch3Fixture();
    $row = batch4History($f);
    $id = batch3Insert('membership_history', $row);
    batch4Rejects(fn () => batch3Insert('membership_history', $row), '23505');
    batch4Rejects(fn () => DB::table('membership_history')->where('id', $id)->update(['reason' => 'rewrite']));
    batch4Rejects(fn () => DB::table('membership_history')->where('id', $id)->delete());
    batch3Insert('membership_history', array_replace($row, ['old_level' => 'VIP', 'change_type' => 'qualification_source']));
    batch3Insert('membership_history', array_replace($row, ['operation_key' => 'new-evaluation']));
    expect(DB::table('membership_history')->count())->toBe(3);
    expect(Schema::hasTable('membership_periods'))->toBeFalse();
});

it('requires fresh matching audit and a correction reference for canonical fact changes', function () {
    $f = batch3Fixture();
    $id = batch3Insert('travel_day_facts', batch4Fact($f));
    batch4Rejects(fn () => DB::table('travel_day_facts')->where('id', $id)->update(['travel_date' => '2026-09-26']));
    batch4Rejects(fn () => DB::table('travel_day_facts')->where('id', $id)->update(['travel_date' => '2026-09-26', 'correction_reference' => 'case:1']));
    $before = batch4Row('travel_day_facts', $id);
    $after = json_encode(array_replace(json_decode($before, true), ['travel_date' => '2026-09-26', 'correction_reference' => 'case:1', '_schema_xact_id' => 'spoof']));
    $audit = batch4Audit('travel_day_facts', $id, $before, $after, $f['operator']);
    expect(json_decode(DB::table('audit_logs')->where('id', $audit)->value('after_values'), true)['_schema_xact_id'])->not->toBe('spoof');
    // An exact historical audit payload from an earlier committed transaction cannot authorize this write.
    batch4Rejects(fn () => DB::table('travel_day_facts')->where('id', $id)->update(['travel_date' => '2026-09-26', 'correction_reference' => 'case:1']));
    batch4Correct('travel_day_facts', $id, ['travel_date' => '2026-09-26', 'correction_reference' => 'case:1'], $f['operator']);
    expect(DB::table('travel_day_facts')->value('travel_date'))->toBe('2026-09-26');
    expect(DB::table('travel_day_facts')->value('source_key'))->toBe(json_decode($before, true)['source_key']);
});

it('rejects wrong audit target or payload and rolls unaudited changes back at actual commit', function () {
    $f = batch3Fixture();
    $id = batch3Insert('travel_day_facts', batch4Fact($f));
    foreach (['wrong-target', 'wrong-before', 'wrong-after'] as $mode) {
        batch4Rejects(function () use ($f, $id, $mode) {
            $before = batch4Row('travel_day_facts', $id);
            DB::table('travel_day_facts')->where('id', $id)->update(['validity_status' => 'Invalid', 'correction_reference' => 'review']);
            batch4Audit('travel_day_facts', $mode === 'wrong-target' ? (string) Str::uuid() : $id,
                $mode === 'wrong-before' ? '{}' : $before, $mode === 'wrong-after' ? '{}' : batch4Row('travel_day_facts', $id), $f['operator']);
        });
    }
    try {
        DB::transaction(fn () => DB::table('travel_day_facts')->where('id', $id)->update(['validity_status' => 'Invalid', 'correction_reference' => 'review']));
        test()->fail('Commit accepted unaudited correction.');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe('23514');
    }
    expect(DB::table('travel_day_facts')->value('validity_status'))->toBe('Valid');
});

it('preserves source provenance and permits audited late participant association without changing import origin', function () {
    $f = batch3Fixture();
    $id = batch3Insert('travel_day_facts', batch4Fact($f, ['participant_id' => null, 'source_type' => 'historical_import', 'imported_at' => '2026-09-30', 'evidence_note' => 'Original evidence']));
    foreach (['source_type' => 'system_trip', 'source_reference' => 'other', 'source_key' => 'other', 'imported_at' => '2026-10-01', 'created_at' => '2026-10-01', 'id' => (string) Str::uuid()] as $column => $value) {
        batch4Rejects(fn () => batch4Correct('travel_day_facts', $id, [$column => $value, 'correction_reference' => 'review'], $f['operator']));
    }
    batch4Rejects(fn () => DB::table('travel_day_facts')->where('id', $id)->delete());
    batch4Correct('travel_day_facts', $id, ['participant_id' => $f['participant'], 'correction_reference' => 'link:review'], $f['operator']);
    expect(DB::table('travel_day_facts')->value('source_type'))->toBe('historical_import');
    expect(DB::table('travel_day_facts')->value('participant_id'))->toBe($f['participant']);
    expect(DB::table('booking_participants')->value('own_settled_at'))->toBeNull();
});

it('accepts audit before or after changes and through released savepoints without allowing a rolled-back audit', function () {
    $f = batch3Fixture();
    $id = batch3Insert('travel_day_facts', batch4Fact($f));
    DB::transaction(function () use ($f, $id) {
        DB::transaction(function () use ($f, $id) {
            $before = batch4Row('travel_day_facts', $id);
            $after = json_encode(array_replace(json_decode($before, true), ['validity_status' => 'Invalid', 'correction_reference' => 'nested']));
            batch4Audit('travel_day_facts', $id, $before, $after, $f['operator']);
        });
        DB::table('travel_day_facts')->where('id', $id)->update(['validity_status' => 'Invalid', 'correction_reference' => 'nested']);
    });
    batch4Rejects(function () use ($f, $id) {
        $before = batch4Row('travel_day_facts', $id);
        DB::table('travel_day_facts')->where('id', $id)->update(['validity_status' => 'Valid']);
        DB::beginTransaction();
        batch4Audit('travel_day_facts', $id, $before, batch4Row('travel_day_facts', $id), $f['operator']);
        DB::rollBack();
    });
});

it('audits first-evidence and participant completion corrections while preserving original date precision', function () {
    $f = batch3Fixture();
    $first = ['first_qualifying_state' => 'FirstConfirmed', 'first_qualifying_participant_id' => $f['participant'], 'first_qualifying_completed_on' => '2026-09-27', 'first_qualifying_verified_by' => $f['operator'], 'first_qualifying_verified_at' => '2026-09-28'];
    batch4Rejects(fn () => DB::table('customers')->where('id', $f['customer'])->update($first));
    batch4Correct('customers', $f['customer'], $first, $f['operator']);
    $completion = ['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-28', 'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'completion'];
    DB::table('booking_participants')->where('id', $f['participant'])->update($completion);
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['actual_completed_on' => '2026-09-26']));
    batch4Correct('booking_participants', $f['participant'], ['actual_completed_on' => '2026-09-26'], $f['operator']);
    batch4Correct('customers', $f['customer'], ['first_qualifying_completed_on' => '2026-09-26'], $f['operator']);
    expect(DB::table('customers')->value('first_qualifying_completed_at'))->toBeNull();
    expect(DB::table('booking_participants')->value('actual_completed_at'))->toBeNull();
    batch4Rejects(fn () => batch4Correct('booking_participants', $f['participant'], ['actual_completed_at' => '2026-09-27 12:00:00+00'], $f['operator']));
    batch4Rejects(fn () => batch4Correct('booking_participants', $f['participant'], ['completion_source_key' => 'replay'], $f['operator']));
});

it('allows first snapshot capture and unresolved decision completion but blocks historical snapshot rewrites', function () {
    $f = batch3Fixture();
    $capture = ['registration_state_snapshot' => 'Guest', 'membership_snapshot_at' => '2026-09-27', 'own_eligibility_outcome' => 'PendingDecision'];
    DB::table('booking_participants')->where('id', $f['participant'])->update($capture);
    foreach ([['membership_snapshot_at' => '2026-09-28'], ['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP'], ['registration_state_snapshot' => null, 'membership_snapshot_at' => null]] as $changes) {
        batch4Rejects(fn () => batch4Correct('booking_participants', $f['participant'], $changes, $f['operator']));
    }
    DB::table('booking_participants')->where('id', $f['participant'])->update(['own_eligibility_outcome' => 'Ineligible', 'own_calculated_suns' => 0, 'own_outcome_reason' => 'Explicit no-award decision']);
    DB::table('booking_participants')->where('id', $f['participant'])->update(['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-28', 'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'done', 'own_settled_at' => '2026-09-28', 'settlement_status' => 'Succeeded']);
    batch4Correct('booking_participants', $f['participant'], ['actual_completed_on' => '2026-09-26', 'settlement_status' => 'NeedsReview'], $f['operator']);
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['own_outcome_reason' => 'silently different']));
    expect(DB::table('booking_participants')->value('own_calculated_suns'))->toBe(0);
    expect(DB::table('booking_participants')->value('own_settled_at'))->not->toBeNull();
});

it('validates grant authority and exclusive expiry at decision capture for history and participants', function (string $decision, bool $valid) {
    $f = batch3Fixture();
    $grant = batch4Grant($f);
    $history = batch4History($f, ['qualification_source' => 'manual_grant', 'manual_grant_id' => $grant, 'evaluated_at' => $decision]);
    $snapshot = ['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Inactive', 'membership_level_snapshot' => 'VIP',
        'membership_snapshot_at' => $decision, 'snapshot_qualification_source' => 'manual_grant', 'snapshot_manual_grant_id' => $grant];
    if ($valid) {
        batch3Insert('membership_history', $history);
        DB::table('booking_participants')->where('id', $f['participant'])->update($snapshot);
        expect(DB::table('membership_history')->count())->toBe(1);
    } else {
        batch4Rejects(fn () => batch3Insert('membership_history', $history));
        batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update($snapshot));
    }
})->with([
    ['2026-09-12 11:59:59+00', false], ['2026-09-12 12:30:00+00', false], ['2026-09-12 13:00:00+00', true],
    ['2027-09-12 11:59:59.999999+00', true], ['2027-09-12 12:00:00+00', false],
]);

it('preserves old manual snapshots after revocation but rejects newly captured decisions at or after revocation', function () {
    $f = batch3Fixture();
    $grant = batch4Grant($f);
    $history = batch4History($f, ['qualification_source' => 'manual_grant', 'manual_grant_id' => $grant]);
    $id = batch3Insert('membership_history', $history);
    DB::table('booking_participants')->where('id', $f['participant'])->update(['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP', 'membership_snapshot_at' => '2026-09-28', 'snapshot_qualification_source' => 'manual_grant', 'snapshot_manual_grant_id' => $grant]);
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-10-01', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Authorized revocation']);
    DB::table('booking_participants')->where('id', $f['participant'])->update(['last_settlement_error' => 'Review only']);
    expect(DB::table('membership_history')->where('id', $id)->value('manual_grant_id'))->toBe($grant);
    batch4Rejects(fn () => batch3Insert('membership_history', array_replace($history, ['operation_key' => 'new', 'evaluated_at' => '2026-10-01'])));
    // Historical evaluation before revocation is not judged against current time.
    batch3Insert('membership_history', array_replace($history, ['operation_key' => 'historical']));
});

it('leaves actual rolling aggregation calendar-window selection and current eligibility to MembershipService', function () {
    $f = batch3Fixture();
    // No facts exist: SQL validates only the supplied decision arithmetic and saved threshold.
    batch3Insert('membership_history', batch4History($f, ['window_start_date' => '2026-09-20', 'actual_travel_days' => 11, 'referral_bonus_days' => 1]));
    batch3Insert('membership_history', batch4History($f, ['old_level' => 'VIP', 'new_level' => 'Normal', 'rolling_level' => 'Normal', 'actual_travel_days' => 11, 'qualifying_days' => 11]));
    expect(DB::table('travel_day_facts')->count())->toBe(0);
    expect(DB::table('customers')->value('registered_at'))->toBeNull();
    expect(DB::table('customers')->value('member_status'))->toBeNull();
    expect(DB::table('membership_history')->count())->toBe(2);
    // A planned Departure or Booked Participant does not constitute verified real travel.
    // Schema stores sourced facts; TravelCompletionService will validate normal settlement evidence.
    batch3Insert('travel_day_facts', batch4Fact($f, ['travel_date' => '2025-01-01']));
    expect(DB::table('booking_participants')->value('travel_status'))->toBe('Booked');
    foreach (['membership_periods', 'referral_bonus_days', 'sun_transactions'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
});

it('protects all referenced parents from deletion and key updates', function () {
    $f = batch3Fixture();
    $verifier = batch3Insert('operators', ['display_name' => 'Verifier only', 'role_reference' => 'Admin']);
    batch3Insert('travel_day_facts', batch4Fact($f, ['verified_by' => $verifier]));
    $changer = batch3Insert('operators', ['display_name' => 'History actor only', 'role_reference' => 'Admin']);
    $customer = batch3Insert('customers', ['display_name' => 'History only']);
    batch3Insert('membership_history', batch4History(array_replace($f, ['customer' => $customer]), ['changed_by' => $changer]));
    foreach ([['booking_participants', $f['participant']], ['operators', $verifier], ['operators', $changer], ['customers', $customer]] as [$table, $id]) {
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->delete(), '23001');
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->update(['id' => (string) Str::uuid()]), '23001');
    }
    $grant = batch4Grant($f);
    batch3Insert('membership_history', batch4History($f, ['qualification_source' => 'manual_grant', 'manual_grant_id' => $grant]));
    // Existing grant immutability is stricter than the composite FK reverse action.
    batch4Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant)->delete());
    batch4Rejects(fn () => DB::table('manual_vip_grants')->where('id', $grant)->update(['id' => (string) Str::uuid()]));
});

it('rejects conflicting date corrections and preserves every original row on rollback', function () {
    $f = batch3Fixture();
    $id = batch3Insert('travel_day_facts', batch4Fact($f));
    batch3Insert('travel_day_facts', batch4Fact($f, ['travel_date' => '2026-09-26']));
    batch4Rejects(fn () => batch4Correct('travel_day_facts', $id, ['travel_date' => '2026-09-26', 'correction_reference' => 'conflict'], $f['operator']), '23505');
    expect(DB::table('travel_day_facts')->where('id', $id)->value('travel_date'))->toBe('2026-09-27');
    expect(DB::table('travel_day_facts')->count())->toBe(2);
    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('serializes travel and snapshot writes against the Customer lock on an independent connection', function () {
    $f = batch3Fixture();
    config(['database.connections.batch4_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('batch4_writer');
    $writer->statement("SET lock_timeout = '150ms'");
    DB::beginTransaction();
    try {
        DB::table('customers')->where('id', $f['customer'])->lockForUpdate()->first();
        foreach (['travel_day_facts' => batch4Fact($f), 'membership_history' => batch4History($f)] as $table => $row) {
            try {
                $writer->table($table)->insert(['id' => (string) Str::uuid()] + $row);
                test()->fail('Concurrent writer bypassed Customer lock.');
            } catch (QueryException $e) {
                expect($e->errorInfo[0])->toBe('55P03');
            }
        }
    } finally {
        DB::rollBack();
        DB::purge('batch4_writer');
    }
    batch3Insert('membership_history', batch4History($f));
    expect(DB::table('membership_history')->count())->toBe(1);
});

it('keeps exact CHECK and trigger manifests with ordinary NULL-distinct uniqueness', function () {
    foreach (['travel_day_facts' => 13, 'membership_history' => 29] as $table => $count) {
        $checks = DB::select("SELECT conname, convalidated FROM pg_constraint WHERE contype='c' AND conrelid=?::regclass", [$table]);
        expect($checks)->toHaveCount($count);
        foreach ($checks as $check) {
            expect($check->conname)->toStartWith('ck_'.$table.'_');
            expect(strlen($check->conname))->toBeLessThanOrEqual(63);
            expect($check->convalidated)->toBeTrue();
        }
    }
    $index = DB::selectOne("SELECT indnullsnotdistinct FROM pg_index WHERE indexrelid='uq_travel_participant_date'::regclass");
    expect($index->indnullsnotdistinct)->toBeFalse();
    expect(DB::selectOne("SELECT pg_get_indexdef('uq_membership_history_operation'::regclass) AS definition")->definition)
        ->toContain('(customer_id, operation_key, change_type)');
    $names = ['trg_membership_history_immutable', 'trg_audit_travel_transaction', 'trg_membership_history_grant_capture', 'trg_participants_grant_capture',
        'trg_participants_membership_snapshot', 'trg_travel_fact_provenance', 'ct_customers_first_evidence_audit', 'ct_participants_completion_audit', 'ct_travel_facts_correction_audit', 'ct_participants_grant_capture', 'ct_membership_history_grant_capture'];
    expect(DB::table('pg_trigger')->whereIn('tgname', $names)->count())->toBe(11);
});

it('rechecks new grant captures against a later revocation in the same transaction', function (string $target) {
    $f = batch3Fixture();
    $grant = batch4Grant($f);
    batch4Rejects(function () use ($f, $grant, $target) {
        if ($target === 'history') {
            batch3Insert('membership_history', batch4History($f, ['manual_grant_id' => $grant, 'qualification_source' => 'manual_grant']));
        } else {
            DB::table('booking_participants')->where('id', $f['participant'])->update(['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP', 'membership_snapshot_at' => '2026-09-28', 'snapshot_qualification_source' => 'manual_grant', 'snapshot_manual_grant_id' => $grant]);
        }
        DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-09-27', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Earlier effective revocation']);
    });
    expect(DB::table('manual_vip_grants')->where('id', $grant)->value('revoked_at'))->toBeNull();
    expect(DB::table('membership_history')->count())->toBe(0);
    expect(DB::table('booking_participants')->value('membership_snapshot_at'))->toBeNull();
})->with(['history', 'participant']);

it('protects decided results before settlement while permitting operational metadata updates', function () {
    $f = batch3Fixture();
    DB::table('booking_participants')->where('id', $f['participant'])->update(['own_eligibility_outcome' => 'PendingDecision']);
    DB::table('booking_participants')->where('id', $f['participant'])->update(['own_eligibility_outcome' => 'Ineligible', 'own_calculated_suns' => 0, 'own_outcome_reason' => 'Original decision']);
    foreach ([['own_outcome_reason' => 'rewrite'], ['own_eligibility_outcome' => 'PendingDecision'], ['own_qualifying_travel_days' => 5]] as $changes) {
        batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update($changes));
    }
    DB::table('booking_participants')->where('id', $f['participant'])->update(['settlement_status' => 'NeedsReview', 'last_settlement_error' => 'Review metadata']);
    expect(DB::table('booking_participants')->value('own_outcome_reason'))->toBe('Original decision');
});
