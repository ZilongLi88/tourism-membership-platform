<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch5');

function batch5MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($path) => 'database/migrations/'.basename($path), array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) < '2026_09_13_040000'))], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Batch 5 requires the isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', batch5MigrationOptions())->assertExitCode(0);
});

function batch5Fixture(): array
{
    $f = batch3Fixture();
    $f['referrer'] = batch3Insert('customers', ['display_name' => 'Referrer']);
    $f['root'] = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    $f['history'] = batch3Insert('referral_relationship_history', batch5History($f));
    DB::table('booking_participants')->where('id', $f['participant'])->update(['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-27', 'completion_confirmed_at' => '2026-09-30', 'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'completion:'.$f['participant']]);
    batch3Insert('travel_day_facts', batch4Fact($f, ['travel_date' => '2026-09-26']));
    batch3Insert('travel_day_facts', batch4Fact($f));
    batch4Correct('customers', $f['customer'], ['first_qualifying_state' => 'FirstConfirmed', 'first_qualifying_participant_id' => $f['participant'], 'first_qualifying_completed_on' => '2026-09-27', 'first_qualifying_verified_by' => $f['operator'], 'first_qualifying_verified_at' => '2026-09-30'], $f['operator']);

    return $f;
}

function batch5History(array $f, array $overrides = []): array
{
    return array_replace(['relationship_id' => $f['root'], 'version' => 1, 'new_referrer_customer_id' => $f['referrer'],
        'relationship_status' => 'Confirmed', 'source_type' => 'explicit_entry', 'source_note' => 'Legitimate explicit Guest entry',
        'submitted_at' => '2026-09-01', 'submitted_by_customer_id' => $f['customer'], 'confirmed_at' => '2026-09-02',
        'effective_from' => '2026-09-01', 'changed_at' => '2026-09-02', 'reason' => 'Initial evidenced relationship'], $overrides);
}

function batch5Event(array $f, array $overrides = []): array
{
    return array_replace(['relationship_history_id' => $f['history'], 'participant_id' => $f['participant'],
        'referrer_customer_id_snapshot' => $f['referrer'], 'referred_customer_id_snapshot' => $f['customer'],
        'first_qualifying_state_snapshot' => 'FirstConfirmed', 'is_first_qualifying_completion' => true,
        'first_completion_source_snapshot' => 'completion:'.$f['participant'], 'source_key' => (string) Str::uuid(),
        'event_business_date' => '2026-09-27', 'eligibility_snapshot_at' => '2026-09-30',
        'registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'Normal',
        'pre_event_qualifying_days' => 2, 'qualification_source_snapshot' => 'rolling', 'qualifying_travel_days' => 2,
        'reward_rate' => 1, 'calculated_suns' => 2, 'eligibility_outcome' => 'Eligible', 'bonus_day_outcome' => 'Awarded',
        'outcome_reason' => 'Verified first qualifying completion', 'reward_rule_version' => 'v1', 'processing_status' => 'Pending'], $overrides);
}

function batch5Bonus(array $f, string $event, array $overrides = []): array
{
    return array_replace(['beneficiary_customer_id' => $f['referrer'], 'referred_customer_id_snapshot' => $f['customer'],
        'relationship_history_id' => $f['history'], 'referral_reward_event_id' => $event, 'effective_date' => '2026-09-27',
        'validity_status' => 'Valid', 'source_key' => (string) Str::uuid()], $overrides);
}

it('migrates the five-file batch and reverses guards and tables without removing prior data', function () {
    $f = batch5Fixture();
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    $expected = ['audit_logs', 'auth_accounts', 'booking_participants', 'bookings', 'cache', 'cache_locks', 'customers', 'departures', 'failed_jobs', 'jobs', 'manual_vip_grants', 'membership_history', 'migrations', 'operators', 'password_reset_tokens', 'referral_bonus_days', 'referral_relationship_history', 'referral_relationships', 'referral_reward_events', 'sessions', 'system_settings', 'tours', 'travel_day_facts'];
    expect($tables())->toBe($expected);
    expect(DB::table('migrations')->count())->toBe(26);
    $this->artisan('migrate:rollback', batch5MigrationOptions(['--step' => 5]))->assertExitCode(0);
    expect(Schema::hasTable('referral_relationships'))->toBeFalse();
    expect(DB::table('booking_participants')->where('id', $f['participant'])->exists())->toBeTrue();
    foreach (['guard_referral_root()', 'guard_referral_history_version()', 'lock_referral_context(uuid,uuid,uuid,uuid)', 'guard_referral_event_write()', 'validate_referral_event_source()', 'guard_referral_bonus_write()', 'validate_referral_bonus_issuance()', 'stamp_referral_bonus_audit()', 'require_referral_bonus_audit()', 'guard_referral_history_immutable()'] as $function) {
        expect(DB::selectOne('SELECT to_regprocedure(?) AS name', ['public.'.$function])->name)->toBeNull();
    }
    $this->artisan('migrate', batch5MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate', batch5MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:reset', batch5MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch5MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:fresh', batch5MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_intersect($tables(), $matches[1]))->toHaveCount(15);
});

it('matches all fifty-seven frozen columns and exact keys indexes and deferred triggers', function () {
    $schema = file_get_contents(base_path('tests/Fixtures/Contracts/physical-columns.md'));
    $tables = ['referral_relationships' => 3, 'referral_relationship_history' => 18, 'referral_reward_events' => 27, 'referral_bonus_days' => 9];
    foreach ($tables as $table => $count) {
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
    $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', array_keys($tables))->pluck('indexdef', 'indexname');
    expect($indexes->keys()->sort()->values()->all())->toBe(['ix_bonus_beneficiary_valid_date', 'ix_bonus_history', 'ix_bonus_valid_date', 'ix_referral_history_effective', 'ix_referral_history_referrer', 'ix_referral_reward_history', 'ix_referral_reward_participant', 'ix_referral_reward_processing', 'ix_referrals_referred', 'pk_referral_bonus_days', 'pk_referral_relationship_history', 'pk_referral_relationships', 'pk_referral_reward_events', 'uq_referral_bonus_reward_event', 'uq_referral_bonus_source_key', 'uq_referral_history_version', 'uq_referral_reward_beneficiary_trip', 'uq_referral_reward_source_key']);
    expect($indexes['ix_bonus_beneficiary_valid_date'])->toContain("WHERE (validity_status = 'Valid'::text)");
    expect($indexes['ix_bonus_valid_date'])->toContain("WHERE (validity_status = 'Valid'::text)");
    expect($indexes['ix_referral_reward_processing'])->toContain('WHERE', 'Pending', 'Failed', 'NeedsReview');
    expect($indexes['ix_referral_history_effective'])->toContain('(relationship_id, effective_from DESC, version DESC)');
    $fks = DB::select("SELECT conname, confdeltype, confupdtype, confmatchtype, convalidated, condeferrable, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype='f' AND conrelid IN ('referral_relationships'::regclass,'referral_relationship_history'::regclass,'referral_reward_events'::regclass,'referral_bonus_days'::regclass)");
    expect($fks)->toHaveCount(17);
    foreach ($fks as $fk) {
        expect($fk->confdeltype)->toBe('r');
        expect($fk->confupdtype)->toBe('r');
        expect($fk->confmatchtype)->toBe('s');
        expect($fk->convalidated)->toBeTrue();
        expect($fk->condeferrable)->toBeFalse();
    }
    $definitions = collect($fks)->pluck('definition', 'conname');
    expect($definitions['fk_referral_reward_participant_owner'])->toContain('FOREIGN KEY (participant_id, referred_customer_id_snapshot) REFERENCES booking_participants(id, customer_id)');
    expect($definitions['fk_referral_reward_grant_owner'])->toContain('FOREIGN KEY (manual_grant_id_snapshot, referrer_customer_id_snapshot) REFERENCES manual_vip_grants(id, customer_id)');
    $triggers = DB::select("SELECT tgname,tgdeferrable,tginitdeferred FROM pg_trigger WHERE tgname IN ('ct_referral_event_source','ct_referral_bonus_issuance','ct_referral_bonus_audit')");
    expect($triggers)->toHaveCount(3);
    foreach ($triggers as $trigger) {
        expect($trigger->tgdeferrable)->toBeTrue();
        expect($trigger->tginitdeferred)->toBeTrue();
    }
});

it('permits Guest relationships duplicate roots self references and cycles because the frozen model adds no such prohibition', function () {
    $f = batch5Fixture();
    $same = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    batch3Insert('referral_relationship_history', batch5History($f, ['relationship_id' => $same, 'new_referrer_customer_id' => $f['customer']]));
    $reverse = batch3Insert('referral_relationships', ['referred_customer_id' => $f['referrer']]);
    batch3Insert('referral_relationship_history', batch5History($f, ['relationship_id' => $reverse, 'new_referrer_customer_id' => $f['customer']]));
    expect(DB::table('referral_relationships')->count())->toBe(3);
    expect(DB::table('auth_accounts')->count())->toBe(0);
    expect(DB::table('customers')->where('id', $f['customer'])->value('registered_at'))->toBeNull();
    expect(DB::table('referral_reward_events')->count())->toBe(0);
    // These facts grant no multi-level reward or permission to enable referrals.
});

it('preserves roots and established history while appending evidenced corrections', function () {
    $f = batch5Fixture();
    foreach ([['referral_relationships', $f['root'], ['referred_customer_id' => $f['referrer']]], ['referral_relationship_history', $f['history'], ['new_referrer_customer_id' => $f['customer']]]] as [$table,$id,$changes]) {
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->update($changes));
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->delete());
    }
    batch4Rejects(fn () => batch3Insert('referral_relationship_history', batch5History($f)), '23505');
    $new = batch3Insert('customers', ['display_name' => 'Correct referrer']);
    $correction = batch5History($f, ['version' => 3, 'old_referrer_customer_id' => $f['referrer'], 'new_referrer_customer_id' => $new, 'changed_by' => $f['operator'], 'effective_from' => '2026-10-01', 'changed_at' => '2026-10-02', 'reason' => 'Verified correction']);
    batch3Insert('referral_relationship_history', $correction);
    batch4Rejects(fn () => batch3Insert('referral_relationship_history', array_replace($correction, ['version' => 2])));
    batch4Rejects(fn () => batch3Insert('referral_relationship_history', array_replace($correction, ['version' => 4, 'old_referrer_customer_id' => $f['referrer']])));
    expect(DB::table('referral_relationship_history')->where('id', $f['history'])->value('new_referrer_customer_id'))->toBe($f['referrer']);
    expect(DB::table('referral_relationship_history')->count())->toBe(2);
});

it('rejects invalid history row contracts', function (array $change) {
    $f = batch5Fixture();
    $root = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    batch4Rejects(fn () => batch3Insert('referral_relationship_history', batch5History($f, array_replace(['relationship_id' => $root], $change))));
})->with([
    [['version' => 0]], [['relationship_status' => 'Active']], [['source_type' => 'guessed']], [['source_note' => ' ']],
    [['reason' => '']], [['source_reference' => ' ']], [['confirmed_at' => null]], [['effective_from' => null]],
    [['submitted_at' => 'infinity']], [['confirmed_at' => 'infinity']], [['effective_from' => '-infinity']], [['changed_at' => 'infinity']],
]);

it('accepts nullable initial Recorded evidence and requires correction actor and matching old referrer', function () {
    $f = batch5Fixture();
    $root = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    batch3Insert('referral_relationship_history', batch5History($f, ['relationship_id' => $root, 'relationship_status' => 'Recorded', 'confirmed_at' => null, 'effective_from' => null, 'submitted_at' => null, 'submitted_by_customer_id' => null]));
    batch4Rejects(fn () => batch3Insert('referral_relationship_history', batch5History($f, ['version' => 2, 'changed_by' => $f['operator']])));
    batch4Rejects(fn () => batch3Insert('referral_relationship_history', batch5History($f, ['version' => 2, 'old_referrer_customer_id' => $f['referrer']])));
    expect(DB::table('referral_relationship_history')->where('id', $f['history'])->value('confirmed_by'))->toBeNull();
});

it('rejects invalid referral event row contracts', function (array $change) {
    $f = batch5Fixture();
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, $change)));
})->with([
    [['first_qualifying_state_snapshot' => 'Missing']], [['registration_state_snapshot' => 'Visitor']], [['member_status_snapshot' => 'Guest']],
    [['membership_level_snapshot' => 'Gold']], [['qualification_source_snapshot' => 'gift']], [['eligibility_outcome' => 'Yes']],
    [['bonus_day_outcome' => 'Yes']], [['processing_status' => 'Done']], [['registration_state_snapshot' => 'Guest']],
    [['member_status_snapshot' => null]], [['member_status_snapshot' => 'Inactive']], [['membership_level_snapshot' => null]],
    [['reward_rate' => null]], [['qualifying_travel_days' => 0]], [['calculated_suns' => null]], [['calculated_suns' => 0]],
    [['pre_event_qualifying_days' => -1]], [['qualifying_travel_days' => -1]], [['reward_rate' => -1]], [['calculated_suns' => -1]],
    [['is_first_qualifying_completion' => null]], [['is_first_qualifying_completion' => false]], [['first_qualifying_state_snapshot' => 'Unknown']],
    [['first_completion_source_snapshot' => null]], [['first_completion_source_snapshot' => '']],
    [['bonus_day_outcome' => 'NotFirst', 'is_first_qualifying_completion' => null]], [['bonus_day_outcome' => 'NotFirst']],
    [['qualification_source_snapshot' => 'manual_grant']], [['processing_status' => 'Succeeded']],
    [['eligibility_outcome' => 'Ineligible']], [['source_key' => '']], [['source_key' => str_repeat('x', 513)]],
    [['outcome_reason' => ' ']], [['reward_rule_version' => ' ']], [['event_business_date' => 'infinity']],
    [['eligibility_snapshot_at' => 'infinity']], [['settled_at' => 'infinity']],
]);

it('enforces event source and beneficiary uniqueness independently of request keys', function () {
    $f = batch5Fixture();
    $row = batch5Event($f);
    batch3Insert('referral_reward_events', $row);
    batch4Rejects(fn () => batch3Insert('referral_reward_events', array_replace($row, ['source_key' => 'new-request'])), '23505');
    $other = batch5Fixture();
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($other, ['source_key' => $row['source_key']])), '23505');
});

it('enforces scalar and composite FKs and rejects cross-customer attribution', function () {
    $f = batch5Fixture();
    batch4Rejects(fn () => batch3Insert('referral_relationships', ['referred_customer_id' => (string) Str::uuid()]), '23503');
    foreach (['relationship_id', 'new_referrer_customer_id', 'source_booking_id', 'submitted_by_customer_id', 'confirmed_by', 'changed_by'] as $field) {
        $root = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
        batch4Rejects(fn () => batch3Insert('referral_relationship_history', batch5History($f, ['relationship_id' => $root, $field => (string) Str::uuid()])), '23503');
    }
    foreach (['relationship_history_id', 'participant_id', 'referrer_customer_id_snapshot', 'referred_customer_id_snapshot'] as $field) {
        batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, [$field => (string) Str::uuid()])), '23503');
    }
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['referred_customer_id_snapshot' => $f['referrer']])), '23503');
    $wrong = batch3Insert('customers', ['display_name' => 'Wrong A']);
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['referrer_customer_id_snapshot' => $wrong])));
    $grant = batch4Grant($f);
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant])), '23503');
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => (string) Str::uuid()])), '23503');
});

it('keeps factual bonus dates separate from later admin and processing timestamps', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f));
    $bonus = batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
    expect(DB::table('referral_bonus_days')->where('id', $bonus)->value('effective_date'))->toBe('2026-09-27');
    expect(DB::table('referral_reward_events')->value('event_business_date'))->toBe('2026-09-27');
    expect(DB::table('booking_participants')->value('completion_confirmed_at'))->toStartWith('2026-09-30');
    expect(DB::table('referral_relationship_history')->value('confirmed_at'))->not->toBe(DB::table('referral_relationship_history')->value('effective_from'));
    batch4Rejects(fn () => DB::table('referral_bonus_days')->where('id', $bonus)->update(['effective_date' => '2026-09-30']));
    batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->update(['event_business_date' => '2026-09-30']));
});

it('rejects processing dates missing actual sources and imported-only reward sources', function () {
    $f = batch5Fixture();
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['event_business_date' => '2026-09-30'])));
    $facts = DB::table('travel_day_facts')->get();
    foreach ($facts as $fact) {
        batch4Correct('travel_day_facts', $fact->id, ['validity_status' => 'Invalid', 'correction_reference' => 'source-review'], $f['operator']);
    }
    batch3Insert('travel_day_facts', batch4Fact($f, ['participant_id' => null, 'source_type' => 'historical_import', 'imported_at' => '2026-10-01', 'evidence_note' => 'Historical source only']));
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f)));
});

it('rejects invalid bonus rows and attribution and duplicate event postings', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f));
    foreach (['beneficiary_customer_id', 'referred_customer_id_snapshot', 'relationship_history_id', 'referral_reward_event_id'] as $field) {
        batch4Rejects(fn () => batch3Insert('referral_bonus_days', batch5Bonus($f, $event, [$field => (string) Str::uuid()])), '23503');
    }
    foreach ([['effective_date' => '2026-09-30'], ['effective_date' => 'infinity'], ['created_at' => 'infinity'], ['validity_status' => 'Pending'], ['source_key' => ''], ['source_key' => str_repeat('x', 513)], ['beneficiary_customer_id' => $f['customer']]] as $changes) {
        batch4Rejects(fn () => batch3Insert('referral_bonus_days', batch5Bonus($f, $event, $changes)));
    }
    $row = batch5Bonus($f, $event);
    batch3Insert('referral_bonus_days', $row);
    batch4Rejects(fn () => batch3Insert('referral_bonus_days', array_replace($row, ['source_key' => 'retry'])), '23505');
    $other = batch5Fixture();
    $otherEvent = batch3Insert('referral_reward_events', batch5Event($other));
    batch4Rejects(fn () => batch3Insert('referral_bonus_days', batch5Bonus($other, $otherEvent, ['source_key' => $row['source_key']])), '23505');
});

it('freezes attribution and decided snapshots while allowing pending decisions and processing metadata', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f, ['first_qualifying_state_snapshot' => 'Unknown', 'is_first_qualifying_completion' => null, 'first_completion_source_snapshot' => null, 'reward_rate' => null, 'calculated_suns' => null, 'eligibility_outcome' => 'PendingDecision', 'bonus_day_outcome' => 'PendingDecision']));
    foreach (['referrer_customer_id_snapshot' => $f['customer'], 'eligibility_snapshot_at' => '2026-10-01', 'membership_level_snapshot' => 'VIP', 'source_key' => 'new', 'reward_rule_version' => 'v2'] as $field => $value) {
        batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->update([$field => $value]));
    }
    DB::table('referral_reward_events')->where('id', $event)->update(['first_qualifying_state_snapshot' => 'FirstConfirmed', 'is_first_qualifying_completion' => true, 'first_completion_source_snapshot' => 'verified-first', 'reward_rate' => 1, 'calculated_suns' => 2, 'eligibility_outcome' => 'Eligible', 'bonus_day_outcome' => 'Awarded', 'outcome_reason' => 'Evidence resolved']);
    foreach ([['calculated_suns' => 999], ['eligibility_outcome' => 'PendingDecision'], ['bonus_day_outcome' => 'PendingDecision'], ['outcome_reason' => 'silent rewrite'], ['is_first_qualifying_completion' => false]] as $change) {
        batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->update($change));
    }
    DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'NeedsReview', 'last_error' => 'Review metadata']);
    expect(DB::table('referral_reward_events')->value('calculated_suns'))->toBe(2);
    batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->delete());
});

it('preserves Guest and Inactive no-award results without inventing first evidence or later catch-up', function (string $registration) {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f, ['registration_state_snapshot' => $registration, 'member_status_snapshot' => $registration === 'Guest' ? null : 'Inactive', 'membership_level_snapshot' => $registration === 'Guest' ? null : 'VIP', 'first_qualifying_state_snapshot' => 'Unknown', 'is_first_qualifying_completion' => null, 'first_completion_source_snapshot' => null, 'reward_rate' => null, 'calculated_suns' => 0, 'eligibility_outcome' => 'Ineligible', 'bonus_day_outcome' => 'Ineligible']));
    batch4Rejects(fn () => batch3Insert('referral_bonus_days', batch5Bonus($f, $event)));
    batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->update(['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP', 'eligibility_outcome' => 'Eligible', 'calculated_suns' => 4, 'reward_rate' => 2]));
    expect(DB::table('referral_reward_events')->value('is_first_qualifying_completion'))->toBeNull();
})->with(['Guest', 'Member']);

it('audits bonus validity corrections without changing attribution or replaying historical date checks', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f));
    $bonus = batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
    batch4Rejects(fn () => DB::table('referral_bonus_days')->where('id', $bonus)->update(['validity_status' => 'Invalid']));
    $before = batch4Row('referral_bonus_days', $bonus);
    $after = json_encode(array_replace(json_decode($before, true), ['validity_status' => 'Invalid']));
    batch4Audit('referral_bonus_days', $bonus, $before, $after, $f['operator']);
    batch4Rejects(fn () => DB::table('referral_bonus_days')->where('id', $bonus)->update(['validity_status' => 'Invalid']));
    $fact = DB::table('travel_day_facts')->where('travel_date', '2026-09-27')->value('id');
    batch4Correct('travel_day_facts', $fact, ['travel_date' => '2026-09-28', 'correction_reference' => 'later-evidence'], $f['operator']);
    batch4Correct('referral_bonus_days', $bonus, ['validity_status' => 'Invalid'], $f['operator']);
    DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'NeedsReview', 'last_error' => 'Later factual correction']);
    expect(DB::table('referral_bonus_days')->value('effective_date'))->toBe('2026-09-27');
    expect(DB::table('referral_reward_events')->value('event_business_date'))->toBe('2026-09-27');
    batch4Rejects(fn () => DB::table('referral_bonus_days')->where('id', $bonus)->delete());
});

it('prevents a second first entitlement after new attribution or another root including prior no-award evidence', function (bool $awarded) {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f, $awarded ? [] : ['eligibility_outcome' => 'Ineligible', 'bonus_day_outcome' => 'Ineligible', 'calculated_suns' => 0]));
    if ($awarded) {
        batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
    }
    $new = batch3Insert('customers', ['display_name' => 'New referrer']);
    $history = batch3Insert('referral_relationship_history', batch5History($f, ['version' => 2, 'old_referrer_customer_id' => $f['referrer'], 'new_referrer_customer_id' => $new, 'changed_by' => $f['operator'], 'effective_from' => '2026-09-25']));
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['relationship_history_id' => $history, 'referrer_customer_id_snapshot' => $new])));
    $root = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    $otherHistory = batch3Insert('referral_relationship_history', batch5History($f, ['relationship_id' => $root, 'new_referrer_customer_id' => $new]));
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['relationship_history_id' => $otherHistory, 'referrer_customer_id_snapshot' => $new])));
    expect(DB::table('referral_reward_events')->count())->toBe(1);
})->with([true, false]);

it('keeps rate selection enablement and Little Suns issuance outside Batch 5', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f, ['reward_rate' => 99, 'calculated_suns' => 7, 'qualifying_travel_days' => 88]));
    DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-10-01']);
    expect(DB::table('referral_reward_events')->value('calculated_suns'))->toBe(7);
    expect(DB::table('referral_bonus_days')->count())->toBe(0);
    foreach (['sun_transactions', 'payments', 'notifications'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    expect(DB::table('system_settings')->count())->toBe(0);
    // No rate equation, current-level lookup, feature/legal switch or ledger-output guard is activated here.
    // Batch 6 validates required successful outputs before any production reward writer can run.
});

it('serializes referral version and event writes against Customer locks on an independent connection', function () {
    $f = batch5Fixture();
    config(['database.connections.batch5_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('batch5_writer');
    $writer->statement("SET lock_timeout = '150ms'");
    DB::beginTransaction();
    try {
        DB::table('customers')->where('id', $f['customer'])->lockForUpdate()->first();
        $rows = ['referral_relationship_history' => batch5History($f, ['version' => 2, 'old_referrer_customer_id' => $f['referrer'], 'changed_by' => $f['operator']]), 'referral_reward_events' => batch5Event($f)];
        foreach ($rows as $table => $row) {
            try {
                $writer->table($table)->insert(['id' => (string) Str::uuid()] + $row);
                test()->fail('Concurrent referral write bypassed its Customer lock.');
            } catch (QueryException $e) {
                expect($e->errorInfo[0])->toBe('55P03');
            }
        }
    } finally {
        DB::rollBack();
        DB::purge('batch5_writer');
    }
    batch3Insert('referral_reward_events', batch5Event($f));
    expect(DB::table('referral_reward_events')->count())->toBe(1);
});

it('prevents later-trip first catch-up after an earlier Ineligible event with unknown first evidence', function () {
    $f = batch5Fixture();
    batch3Insert('referral_reward_events', batch5Event($f, ['first_qualifying_state_snapshot' => 'Unknown', 'is_first_qualifying_completion' => null, 'first_completion_source_snapshot' => null, 'eligibility_outcome' => 'Ineligible', 'bonus_day_outcome' => 'Ineligible', 'calculated_suns' => 0]));
    $p = batch3Insert('booking_participants', array_replace(batch3Participant($f['booking'], $f['customer']), ['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-28', 'completion_confirmed_at' => '2026-09-30', 'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'later-trip']));
    batch3Insert('travel_day_facts', batch4Fact($f, ['participant_id' => $p, 'travel_date' => '2026-09-28']));
    batch4Correct('customers', $f['customer'], ['first_qualifying_participant_id' => $p, 'first_qualifying_completed_on' => '2026-09-28'], $f['operator']);
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['participant_id' => $p, 'event_business_date' => '2026-09-28'])));
    expect(DB::table('referral_reward_events')->count())->toBe(1);
});

it('holds competing confirmed roots and superseded history for review rather than guessing attribution', function () {
    $f = batch5Fixture();
    $other = batch3Insert('customers', ['display_name' => 'Other referrer']);
    $newHistory = batch3Insert('referral_relationship_history', batch5History($f, ['version' => 2, 'old_referrer_customer_id' => $f['referrer'], 'new_referrer_customer_id' => $other, 'changed_by' => $f['operator'], 'effective_from' => '2026-09-25']));
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f)));
    $root = batch3Insert('referral_relationships', ['referred_customer_id' => $f['customer']]);
    batch3Insert('referral_relationship_history', batch5History($f, ['relationship_id' => $root]));
    batch4Rejects(fn () => batch3Insert('referral_reward_events', batch5Event($f, ['relationship_history_id' => $newHistory, 'referrer_customer_id_snapshot' => $other])));
    expect(DB::table('referral_relationships')->count())->toBe(2);
});

it('validates source facts using final state even when facts follow the event INSERT', function (bool $matching) {
    $f = batch5Fixture();
    $p = batch3Insert('booking_participants', array_replace(batch3Participant($f['booking'], $f['customer']), ['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-28', 'completion_confirmed_at' => '2026-09-30', 'completion_confirmed_by' => $f['operator'], 'completion_source_key' => 'later-trip']));
    $write = function () use ($f, $p, $matching) {
        batch3Insert('referral_reward_events', batch5Event($f, ['participant_id' => $p, 'event_business_date' => '2026-09-28', 'is_first_qualifying_completion' => false, 'bonus_day_outcome' => 'NotFirst']));
        batch3Insert('travel_day_facts', batch4Fact($f, ['participant_id' => $p, 'travel_date' => $matching ? '2026-09-28' : '2026-09-29']));
    };
    if ($matching) {
        DB::transaction($write);
        expect(DB::table('referral_reward_events')->count())->toBe(1);
    } else {
        batch4Rejects($write);
        expect(DB::table('referral_reward_events')->count())->toBe(0);
    }
})->with([true, false]);

it('validates the final resolved event when bonus INSERT precedes decision resolution', function () {
    $f = batch5Fixture();
    DB::transaction(function () use ($f) {
        $event = batch3Insert('referral_reward_events', batch5Event($f, ['eligibility_outcome' => 'PendingDecision', 'bonus_day_outcome' => 'PendingDecision', 'calculated_suns' => null, 'reward_rate' => null]));
        batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
        DB::table('referral_reward_events')->where('id', $event)->update(['eligibility_outcome' => 'Eligible', 'bonus_day_outcome' => 'Awarded', 'calculated_suns' => 2, 'reward_rate' => 1]);
    });
    expect(DB::table('referral_bonus_days')->count())->toBe(1);
});

it('checks grant ownership and original decision timing but preserves old snapshots after revocation', function () {
    $f = batch5Fixture();
    $grant = batch4Grant(array_replace($f, ['customer' => $f['referrer']]));
    $row = batch5Event($f, ['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant, 'membership_level_snapshot' => 'VIP']);
    foreach (['2026-09-12 12:30:00+00', '2027-09-12 12:00:00+00'] as $date) {
        batch4Rejects(fn () => batch3Insert('referral_reward_events', array_replace($row, ['eligibility_snapshot_at' => $date])));
    }
    batch4Rejects(function () use ($f, $grant, $row) {
        batch3Insert('referral_reward_events', $row);
        DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-09-29', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Earlier revocation']);
    });
    $event = batch3Insert('referral_reward_events', $row);
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-10-01', 'revoked_by' => $f['operator'], 'revocation_reason' => 'Later revocation']);
    DB::table('referral_reward_events')->where('id', $event)->update(['last_error' => 'Metadata only']);
    expect(DB::table('referral_reward_events')->value('manual_grant_id_snapshot'))->toBe($grant);
});

it('rejects unaudited bonus correction at actual COMMIT and supports nested savepoint audit', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f));
    $bonus = batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
    try {
        DB::transaction(fn () => DB::table('referral_bonus_days')->where('id', $bonus)->update(['validity_status' => 'Invalid']));
        test()->fail('Unaudited bonus correction committed.');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe('23514');
    }
    DB::transaction(function () use ($f, $bonus) {
        DB::transaction(fn () => batch4Correct('referral_bonus_days', $bonus, ['validity_status' => 'Invalid'], $f['operator']));
    });
    expect(DB::table('referral_bonus_days')->value('validity_status'))->toBe('Invalid');
});

it('rejects destructive referenced-parent operations and keeps established source facts', function () {
    $f = batch5Fixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f));
    batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
    foreach ([['customers', $f['referrer']], ['booking_participants', $f['participant']]] as [$table,$id]) {
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->delete(), '23001');
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->update(['id' => (string) Str::uuid()]), '23001');
    }
    // Source guards reject changes before FK reverse actions can run on immutable roots/history/events.
    foreach ([['referral_relationships', $f['root']], ['referral_relationship_history', $f['history']], ['referral_reward_events', $event]] as [$table,$id]) {
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->delete());
        batch4Rejects(fn () => DB::table($table)->where('id', $id)->update(['id' => (string) Str::uuid()]));
    }
});

it('retains exact named CHECK and trigger counts without speculative source indexes', function () {
    foreach (['referral_relationships' => 1, 'referral_relationship_history' => 12, 'referral_reward_events' => 29, 'referral_bonus_days' => 5] as $table => $count) {
        $checks = DB::select("SELECT conname,convalidated FROM pg_constraint WHERE contype='c' AND conrelid=?::regclass", [$table]);
        expect($checks)->toHaveCount($count);
        foreach ($checks as $check) {
            expect($check->conname)->toStartWith('ck_'.$table.'_');
            expect(strlen($check->conname))->toBeLessThanOrEqual(63);
            expect($check->convalidated)->toBeTrue();
        }
    }
    $names = ['trg_referral_history_immutable', 'trg_referral_root_guard', 'trg_referral_history_version', 'trg_referral_event_write', 'ct_referral_event_source', 'trg_referral_bonus_write', 'ct_referral_bonus_issuance', 'trg_audit_referral_transaction', 'ct_referral_bonus_audit'];
    expect(DB::table('pg_trigger')->whereIn('tgname', $names)->count())->toBe(9);
});
