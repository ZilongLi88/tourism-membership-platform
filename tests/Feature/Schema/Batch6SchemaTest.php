<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('schema', 'batch6');

function batch6MigrationOptions(array $extra = []): array
{
    return array_replace(['--database' => 'pgsql', '--force' => true, '--path' => array_map(fn ($path) => 'database/migrations/'.basename($path), array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) < '2026_09_14_050000'))], $extra);
}

beforeEach(function () {
    if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Batch 6 requires the isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', batch6MigrationOptions())->assertExitCode(0);
});

function batch6Payment(array $f, array $changes = []): array
{
    return array_replace(['booking_id' => $f['booking'], 'payer_customer_id' => $f['customer'], 'amount_received' => '120.00', 'currency' => 'NZD', 'received_at' => '2026-09-13', 'confirmed_at' => '2026-09-14', 'confirmed_by' => $f['operator'], 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid()], $changes);
}
function batch6Refund(array $f, array $changes = []): array
{
    return array_replace(['booking_id' => $f['booking'], 'payment_id' => $f['payment'], 'participant_id' => $f['participant'], 'confirmed_cash_refund_amount' => '10.00', 'confirmed_by' => $f['operator'], 'confirmed_at' => '2026-09-15', 'reason' => 'Explicit independent cash decision', 'status' => 'Pending', 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid()], $changes);
}
function batch6Ledger(array $f, array $changes = []): array
{
    return array_replace(['customer_id' => $f['customer'], 'transaction_type' => 'manual_adjustment', 'signed_suns' => 100, 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid(), 'business_date' => '2026-09-13', 'performed_by' => $f['operator'], 'reason' => 'Explicit audited adjustment'], $changes);
}
function batch6Adjust(array $f, array $changes = []): string
{
    return DB::transaction(function () use ($f, $changes) {
        $row = batch6Ledger($f, $changes);
        $id = batch3Insert('sun_transactions', $row);
        batch3Insert('audit_logs', ['entity_type' => 'SunTransaction', 'entity_id' => $id, 'action' => 'adjust', 'after_values' => json_encode(['customer_id' => $row['customer_id'], 'signed_suns' => $row['signed_suns'], 'correction_of_transaction_id' => $row['correction_of_transaction_id'] ?? null]), 'performed_by' => $row['performed_by'], 'actor_kind' => 'Operator', 'performed_at' => '2026-09-13', 'reason' => $row['reason'], 'operation_key' => $row['operation_key']]);

        return $id;
    });
}
function batch6Setting(array $f, array $changes = []): array
{
    return array_replace(['setting_key' => 'sun_nzd_value', 'version' => 1, 'value' => '0.335000', 'value_type' => 'decimal', 'effective_from' => '2026-09-01', 'changed_at' => '2026-09-01', 'changed_by' => $f['operator'], 'reason' => 'Original exact value'], $changes);
}
function batch6Allocation(array $f, array $changes = []): array
{
    return array_replace(['redemption_transaction_id' => $f['debit'], 'participant_id' => $f['participant'], 'suns_used' => 3, 'sun_value_snapshot' => '0.335000', 'sun_discount_amount' => '1.01', 'setting_version_id' => $f['setting'], 'allocated_at' => '2026-09-13', 'allocation_source_key' => (string) Str::uuid()], $changes);
}
function batch6Redemption(array $f, array $changes = []): array
{
    return array_replace(['customer_id' => $f['customer'], 'transaction_type' => 'redemption', 'signed_suns' => -3, 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid(), 'source_booking_id' => $f['booking'], 'sun_value_snapshot' => '0.335000', 'nzd_amount_snapshot' => '1.01', 'setting_version_id' => $f['setting'], 'business_date' => '2026-09-13', 'posted_at' => '2026-09-13'], $changes);
}
function batch6Fixture(): array
{
    $f = batch3Fixture();
    $f['payment'] = batch3Insert('payments', batch6Payment($f));
    $f['setting'] = DB::table('system_settings')->where('setting_key', 'sun_nzd_value')->value('id') ?? batch3Insert('system_settings', batch6Setting($f));
    $f['credit'] = batch6Adjust($f);
    DB::transaction(function () use (&$f) {
        $f['debit'] = batch3Insert('sun_transactions', batch6Redemption($f));
        $f['allocation'] = batch3Insert('sun_redemption_allocations', batch6Allocation($f));
        DB::table('booking_participants')->where('id', $f['participant'])->update(['suns_used_total' => 3, 'sun_discount_amount_total' => '1.01', 'cash_amount' => '118.99']);
    });
    $f['operation'] = (string) Str::uuid();
    $f['audit'] = batch3Insert('audit_logs', ['entity_type' => 'BookingParticipant', 'entity_id' => $f['participant'], 'action' => 'cancel', 'performed_by' => $f['operator'], 'actor_kind' => 'Operator', 'performed_at' => '2026-09-15', 'reason' => 'Explicit cancellation decision', 'operation_key' => $f['operation']]);

    return $f;
}
function batch6Return(array $f, array $changes = []): array
{
    return array_replace(['original_allocation_id' => $f['allocation'], 'cancellation_audit_id' => $f['audit'], 'operation_key' => $f['operation'], 'return_suns' => 1, 'confirmed_by' => $f['operator'], 'confirmed_at' => '2026-09-15', 'reason' => 'Independently confirmed return', 'status' => 'Pending'], $changes);
}
function batch6ReturnLedger(array $f, string $return, array $changes = []): array
{
    return array_replace(['customer_id' => $f['customer'], 'transaction_type' => 'redemption_refund', 'signed_suns' => 1, 'operation_key' => $f['operation'], 'source_key' => (string) Str::uuid(), 'source_booking_id' => $f['booking'], 'source_participant_id' => $f['participant'], 'original_redemption_id' => $f['debit'], 'sun_return_id' => $return, 'sun_value_snapshot' => '0.335000', 'setting_version_id' => $f['setting'], 'business_date' => '2026-09-16', 'posted_at' => '2026-09-17'], $changes);
}
function batch6Own(array $f, array $changes = []): array
{
    return array_replace(['customer_id' => $f['customer'], 'transaction_type' => 'own_travel_reward', 'signed_suns' => 2, 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid(), 'source_booking_id' => $f['booking'], 'source_participant_id' => $f['participant'], 'membership_level_snapshot' => 'Normal', 'reward_rate' => 1, 'reward_rule_version' => 'v1', 'business_date' => '2026-09-27', 'posted_at' => '2026-09-30'], $changes);
}
function batch6OwnFixture(): array
{
    $f = batch5Fixture();
    DB::table('booking_participants')->where('id', $f['participant'])->update(['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'Normal', 'membership_snapshot_at' => '2026-09-27', 'snapshot_qualification_source' => 'rolling', 'own_reward_rate' => 1, 'own_reward_rule_version' => 'v1', 'own_qualifying_travel_days' => 2, 'own_calculated_suns' => 2, 'own_eligibility_outcome' => 'Eligible']);

    return $f;
}

it('migrates the nine-file batch cleanly and rolls back rebuilds and fresh migrates in isolation', function () {
    $f = batch6Fixture();
    expect(DB::table('migrations')->count())->toBe(35);
    $tables = fn () => DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all();
    $expected = $tables();
    expect($expected)->toHaveCount(28);
    $this->artisan('migrate:rollback', batch6MigrationOptions(['--step' => 9]))->assertExitCode(0);
    expect(Schema::hasTable('payments'))->toBeFalse();
    expect(DB::table('customers')->where('id', $f['customer'])->exists())->toBeTrue();
    foreach (['lock_financial_context(uuid,uuid)', 'validate_sun_return(uuid)', 'validate_ledger_source()', 'check_settlement_outputs()'] as $signature) {
        expect(DB::selectOne('SELECT to_regprocedure(?) AS name', ['public.'.$signature])->name)->toBeNull();
    }
    $this->artisan('migrate', batch6MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:reset', batch6MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe(['migrations']);
    $this->artisan('migrate', batch6MigrationOptions())->assertExitCode(0);
    $this->artisan('migrate:fresh', batch6MigrationOptions())->assertExitCode(0);
    expect($tables())->toBe($expected);
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $matches);
    expect($matches[1])->toHaveCount(23);
    expect(array_intersect($tables(), $matches[1]))->toHaveCount(20);
    expect(array_intersect($tables(), ['vip_activities', 'vip_activity_registrations', 'notifications']))->toBe([]);
});

it('matches all seventy-two frozen columns and PostgreSQL keys and deferred trigger contracts', function () {
    $schema = file_get_contents(base_path('tests/Fixtures/Contracts/physical-columns.md'));
    $tables = ['payments' => 13, 'refunds' => 16, 'sun_transactions' => 22, 'sun_redemption_allocations' => 9, 'sun_returns' => 12];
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
    $fks = DB::select("SELECT conname, confdeltype, confupdtype, condeferrable, convalidated, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype='f' AND conrelid IN ('payments'::regclass,'refunds'::regclass,'sun_transactions'::regclass,'sun_redemption_allocations'::regclass,'sun_returns'::regclass)");
    expect($fks)->toHaveCount(23);
    foreach ($fks as $fk) {
        expect($fk->confdeltype)->toBe('r');
        expect($fk->confupdtype)->toBe('r');
        expect($fk->condeferrable)->toBeFalse();
        expect($fk->convalidated)->toBeTrue();
    }
    $definitions = collect($fks)->pluck('definition', 'conname');
    expect($definitions['fk_refunds_payment_booking'])->toContain('FOREIGN KEY (payment_id, booking_id) REFERENCES payments(id, booking_id)');
    expect($definitions['fk_refunds_participant_booking'])->toContain('FOREIGN KEY (participant_id, booking_id) REFERENCES booking_participants(id, booking_id)');
    expect($definitions['fk_sun_transactions_sun_return_id'])->toContain('REFERENCES sun_returns(id)');
    $indexes = DB::table('pg_indexes')->whereIn('tablename', array_keys($tables))->pluck('indexdef', 'indexname');
    expect($indexes)->toHaveCount(30);
    expect($indexes['ux_sun_own_once'])->toContain('UNIQUE', "WHERE (transaction_type = 'own_travel_reward'::text)");
    foreach (['ix_sun_booking', 'ix_sun_participant', 'ix_sun_original_redemption', 'ix_sun_correction', 'ix_refunds_processing', 'ix_sun_returns_status', 'ix_sun_returns_refund'] as $index) {
        expect($indexes[$index])->toContain('WHERE');
    }
    foreach (['uq_sun_return', 'uq_sun_referral_event'] as $index) {
        expect(DB::selectOne('SELECT indnullsnotdistinct FROM pg_index WHERE indexrelid=?::regclass', [$index])->indnullsnotdistinct)->toBeFalse();
    }
    $triggers = DB::select("SELECT tgname,tgdeferrable,tginitdeferred FROM pg_trigger WHERE tgname IN ('ct_redemption_allocations','ct_participant_allocations','ct_cash_refunds','ct_sun_return_pair','ct_ledger_source','ct_financial_outputs')");
    expect($triggers)->toHaveCount(12);
    foreach ($triggers as $trigger) {
        expect($trigger->tgdeferrable)->toBeTrue();
        expect($trigger->tginitdeferred)->toBeTrue();
    }
});

it('rejects invalid payment row evidence', function (array $changes, string $state) {
    $f = batch3Fixture();
    batch4Rejects(fn () => batch3Insert('payments', batch6Payment($f, $changes)), $state);
})->with([
    [['amount_received' => '0'], '23514'], [['amount_received' => '-1'], '23514'], [['amount_received' => 'NaN'], '23514'], [['amount_received' => 'Infinity'], '22003'], [['amount_received' => 'money'], '22P02'], [['currency' => 'USD'], '23514'], [['payer_customer_id' => null], '23514'], [['received_at' => 'infinity'], '23514'], [['source_key' => ' '], '23514'], [['source_key' => str_repeat('x', 513)], '23514'], [['booking_id' => '00000000-0000-0000-0000-000000000001'], '23503'], [['confirmed_by' => '00000000-0000-0000-0000-000000000001'], '23503'], [['payer_customer_id' => '00000000-0000-0000-0000-000000000001'], '23503'],
]);

it('preserves exact receipts without requiring a Customer payer or a globally unique bank reference', function () {
    $f = batch3Fixture();
    $row = batch6Payment($f, ['payer_customer_id' => null, 'payer_description' => 'Offline payer', 'receipt_reference' => 'bank-local-1', 'amount_received' => '123456789012.34']);
    $id = batch3Insert('payments', $row);
    batch3Insert('payments', array_replace($row, ['source_key' => 'other-bank:1']));
    expect(DB::table('payments')->where('id', $id)->value('amount_received'))->toBe('123456789012.34');
    batch4Rejects(fn () => batch3Insert('payments', $row), '23505');
    batch4Rejects(fn () => DB::table('payments')->where('id', $id)->update(['amount_received' => '1']));
    batch4Rejects(fn () => DB::table('payments')->where('id', $id)->delete());
    batch4Rejects(fn () => DB::table('operators')->where('id', $f['operator'])->update(['id' => (string) Str::uuid()]), '23001');
});

it('rejects invalid refund contracts', function (array $changes) {
    $f = batch6Fixture();
    batch4Rejects(fn () => batch3Insert('refunds', batch6Refund($f, $changes)));
})->with([
    [['suggested_cash_refund_amount' => '-1']], [['confirmed_cash_refund_amount' => '-1']], [['actual_cash_refund_amount' => 'NaN']], [['status' => 'Paid']], [['status' => 'Succeeded']], [['status' => 'Failed']], [['status' => 'NeedsReview', 'failure_information' => ' ']], [['confirmed_at' => '-infinity']], [['reason' => '']],
]);

it('enforces composite cash ownership reservations execution evidence and immutable decisions', function () {
    $f = batch6Fixture();
    $other = batch3Fixture();
    batch4Rejects(fn () => batch3Insert('refunds', batch6Refund($f, ['participant_id' => $other['participant']])), '23503');
    batch4Rejects(fn () => batch3Insert('refunds', batch6Refund($f, ['booking_id' => $other['booking']])), '23503');
    $id = batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '100']));
    batch4Rejects(fn () => batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '21'])));
    DB::table('refunds')->where('id', $id)->update(['status' => 'Failed', 'failure_information' => 'Uncertain transfer; reconcile']);
    batch4Rejects(fn () => batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '21'])));
    DB::table('refunds')->where('id', $id)->update(['status' => 'NeedsReview', 'actual_cash_refund_amount' => '110', 'executed_at' => '2026-09-16', 'execution_reference' => 'external-1']);
    batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '10']));
    expect(DB::table('refunds')->where('id', $id)->value('actual_cash_refund_amount'))->toBe('110.00');
    batch4Rejects(fn () => DB::table('refunds')->where('id', $id)->update(['confirmed_cash_refund_amount' => '110']));
    batch4Rejects(fn () => DB::table('refunds')->where('id', $id)->update(['actual_cash_refund_amount' => '100']));
    batch4Rejects(fn () => DB::table('refunds')->where('id', $id)->update(['status' => 'Succeeded']));
    batch4Rejects(fn () => DB::table('refunds')->where('id', $id)->delete());
});

it('allows explicit zero cash decisions and records successful actual cash without duplicate reservation', function () {
    $f = batch6Fixture();
    $id = batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '60']));
    DB::table('refunds')->where('id', $id)->update(['status' => 'Succeeded', 'actual_cash_refund_amount' => '60', 'executed_at' => '2026-09-16', 'execution_reference' => 'cash-1']);
    batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '60']));
    batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '0']));
    expect(DB::table('refunds')->sum('confirmed_cash_refund_amount'))->toBe('120.00');
    expect(DB::table('sun_returns')->count())->toBe(0);
});

it('rejects invalid ledger numeric sign source and vocabulary contracts', function (array $changes, string $state) {
    $f = batch3Fixture();
    batch4Rejects(fn () => batch6Adjust($f, $changes), $state);
})->with([
    [['signed_suns' => 0], '23514'], [['signed_suns' => '1.2'], '22P02'], [['signed_suns' => 'NaN'], '22P02'], [['signed_suns' => '2147483648'], '22003'], [['transaction_type' => 'balance'], '23514'], [['transaction_type' => 'own_travel_reward'], '23514'], [['transaction_type' => 'redemption'], '23514'], [['reward_rate' => 1], '23514'], [['sun_value_snapshot' => '1'], '23514'], [['reason' => null], '23514'], [['performed_by' => null], '23514'], [['business_date' => 'infinity'], '23514'], [['source_key' => ''], '23514'], [['customer_id' => '00000000-0000-0000-0000-000000000001'], '23503'],
]);

it('requires append-only same-transaction adjustment evidence and same-owner corrections', function () {
    $f = batch6Fixture();
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Ledger($f)));
    $id = batch6Adjust($f, ['signed_suns' => -1, 'correction_of_transaction_id' => $f['credit']]);
    batch4Rejects(fn () => DB::table('sun_transactions')->where('id', $id)->update(['signed_suns' => -2]));
    batch4Rejects(fn () => DB::table('sun_transactions')->where('id', $id)->delete());
    $other = batch3Fixture();
    batch4Rejects(fn () => batch6Adjust($other, ['correction_of_transaction_id' => $f['credit']]));
    $row = batch6Ledger($f);
    batch6Adjust($f, $row);
    batch4Rejects(fn () => batch6Adjust($f, $row), '23505');
    expect(DB::table('sun_transactions')->where('customer_id', $f['customer'])->sum('signed_suns'))->toBe(196);
});

it('rejects malformed or precision-losing effective Sun value settings', function (array $changes) {
    $f = batch3Fixture();
    batch4Rejects(fn () => batch3Insert('system_settings', batch6Setting($f, $changes)));
})->with([
    [['value' => '0']], [['value' => '-1']], [['value' => 'NaN']], [['value' => 'Infinity']], [['value' => 'nonsense']], [['value' => '0.0000001']], [['value' => '1000000']], [['value_type' => 'integer']],
]);

it('requires complete exact original debit allocations and Participant totals at commit', function () {
    $f = batch6Fixture();
    expect(DB::table('sun_redemption_allocations')->value('sun_discount_amount'))->toBe('1.01');
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Redemption($f)));
    batch4Rejects(fn () => batch3Insert('booking_participants', array_replace(batch3Participant($f['booking'], $f['customer']), ['suns_used_total' => 1])));
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['suns_used_total' => 2]));
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['sun_discount_amount_total' => '1.00']));
    foreach ([['suns_used' => 0], ['suns_used' => -1], ['sun_value_snapshot' => 'NaN'], ['sun_discount_amount' => '1.00'], ['redemption_transaction_id' => $f['credit']]] as $changes) {
        batch4Rejects(fn () => batch3Insert('sun_redemption_allocations', batch6Allocation($f, $changes)));
    }
    $other = batch3Fixture();
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['booking_id' => $other['booking']]));
    batch4Rejects(fn () => DB::table('sun_redemption_allocations')->where('id', $f['allocation'])->update(['suns_used' => 2]));
    batch4Rejects(fn () => DB::table('sun_redemption_allocations')->where('id', $f['allocation'])->delete());
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Redemption($f, ['signed_suns' => -98])));
});

it('allows multiple allocation lines to the same Guest and keeps payer ownership distinct from traveler', function () {
    $f = batch6Fixture();
    $guest = batch3Insert('customers', ['display_name' => 'Other guest']);
    $participant = batch3Insert('booking_participants', batch3Participant($f['booking'], $guest));
    DB::transaction(function () use ($f, $participant) {
        $debit = batch3Insert('sun_transactions', batch6Redemption($f, ['signed_suns' => -2, 'nzd_amount_snapshot' => '0.68']));
        foreach ([1, 2] as $line) {
            batch3Insert('sun_redemption_allocations', batch6Allocation($f, ['redemption_transaction_id' => $debit, 'participant_id' => $participant, 'suns_used' => 1, 'sun_discount_amount' => '0.34']));
        }
        DB::table('booking_participants')->where('id', $participant)->update(['suns_used_total' => 2, 'sun_discount_amount_total' => '0.68']);
    });
    expect(DB::table('sun_redemption_allocations')->where('participant_id', $participant)->count())->toBe(2);
    expect(DB::table('auth_accounts')->count())->toBe(0);
    // Exact cash pricing, current rate, capacity and authorization remain service decisions.
    expect(DB::table('booking_participants')->where('id', $participant)->value('cash_amount'))->toBe('120.00');
});

it('rejects stale setting selections and permits exact tiny values rounding to zero cents', function () {
    $f = batch6Fixture();
    $new = batch3Insert('system_settings', batch6Setting($f, ['version' => 2, 'value' => '0.000001', 'effective_from' => '2026-09-12']));
    batch4Rejects(function () use ($f) {
        $debit = batch3Insert('sun_transactions', batch6Redemption($f));
        batch3Insert('sun_redemption_allocations', batch6Allocation($f, ['redemption_transaction_id' => $debit]));
        DB::table('booking_participants')->where('id', $f['participant'])->update(['suns_used_total' => 6, 'sun_discount_amount_total' => '2.02']);
    });
    DB::transaction(function () use ($f, $new) {
        $debit = batch3Insert('sun_transactions', batch6Redemption($f, ['signed_suns' => -1, 'sun_value_snapshot' => '0.000001', 'nzd_amount_snapshot' => '0', 'setting_version_id' => $new]));
        batch3Insert('sun_redemption_allocations', batch6Allocation($f, ['redemption_transaction_id' => $debit, 'suns_used' => 1, 'sun_value_snapshot' => '0.000001', 'sun_discount_amount' => '0', 'setting_version_id' => $new]));
        DB::table('booking_participants')->where('id', $f['participant'])->update(['suns_used_total' => 4]);
    });
    expect(DB::table('sun_redemption_allocations')->count())->toBe(2);
});

it('rejects invalid Sun return contracts and reserves uncertain quantities', function () {
    $f = batch6Fixture();
    foreach ([['return_suns' => 0], ['return_suns' => 4], ['status' => 'Succeeded'], ['status' => 'Failed'], ['status' => 'Unknown']] as $changes) {
        batch4Rejects(fn () => batch3Insert('sun_returns', batch6Return($f, $changes)));
    }
    $id = batch3Insert('sun_returns', batch6Return($f, ['return_suns' => 2, 'status' => 'NeedsReview', 'failure_information' => 'Uncertain result']));
    batch4Rejects(fn () => batch3Insert('sun_returns', batch6Return($f)), '23505');
    batch4Rejects(fn () => DB::table('sun_returns')->where('id', $id)->update(['return_suns' => 1]));
    batch4Rejects(fn () => DB::table('sun_returns')->where('id', $id)->delete());
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6ReturnLedger($f, $id, ['signed_suns' => 2])));
    expect(DB::table('sun_transactions')->where('transaction_type', 'redemption_refund')->count())->toBe(0);
});

it('pairs successful Sun returns with exactly one original-owner original-value posting without requiring cash', function () {
    $f = batch6Fixture();
    $id = batch3Insert('sun_returns', batch6Return($f));
    batch4Rejects(fn () => DB::table('sun_returns')->where('id', $id)->update(['status' => 'Succeeded', 'executed_at' => '2026-09-16']));
    foreach ([['signed_suns' => 2], ['sun_value_snapshot' => '1'], ['original_redemption_id' => $f['credit']], ['source_participant_id' => batch3Fixture()['participant']], ['nzd_amount_snapshot' => '5']] as $changes) {
        batch4Rejects(function () use ($f, $id, $changes) {
            DB::table('sun_returns')->where('id', $id)->update(['status' => 'Succeeded', 'executed_at' => '2026-09-16']);
            batch3Insert('sun_transactions', batch6ReturnLedger($f, $id, $changes));
        });
    }
    DB::transaction(function () use ($f, $id) {
        // Posting may precede the final status update because the pair is deferred.
        batch3Insert('sun_transactions', batch6ReturnLedger($f, $id));
        DB::table('sun_returns')->where('id', $id)->update(['status' => 'Succeeded', 'executed_at' => '2026-09-16']);
    });
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6ReturnLedger($f, $id)), '23505');
    expect(DB::table('sun_returns')->where('id', $id)->value('refund_id'))->toBeNull();
    expect(DB::table('booking_participants')->where('id', $f['participant'])->value('suns_used_total'))->toBe(3);
    expect(DB::table('sun_transactions')->where('customer_id', $f['customer'])->sum('signed_suns'))->toBe(98);
});

it('requires exact Own source decisions and rejects false success without a ledger', function () {
    $f = batch6OwnFixture();
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']));
    foreach ([['signed_suns' => 3], ['reward_rate' => 2], ['membership_level_snapshot' => 'VIP'], ['business_date' => '2026-09-30'], ['customer_id' => $f['referrer']], ['reward_rule_version' => 'new']] as $changes) {
        batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Own($f, $changes)));
    }
    DB::transaction(function () use ($f) {
        DB::table('booking_participants')->where('id', $f['participant'])->update(['own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']);
        batch3Insert('sun_transactions', batch6Own($f));
    });
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Own($f)), '23505');
    expect(DB::table('sun_transactions')->value('business_date'))->toBe('2026-09-27');
    // Saved rate is checked, not today's membership or referral switch.
    expect(DB::table('system_settings')->count())->toBe(0);
});

it('requires all referral outputs at settlement and preserves factual dates after later confirmation', function () {
    $f = batch6OwnFixture();
    $event = batch3Insert('referral_reward_events', batch5Event($f));
    $ledger = batch6Own($f, ['customer_id' => $f['referrer'], 'transaction_type' => 'referral_travel_reward', 'referral_reward_event_id' => $event]);
    batch4Rejects(fn () => DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']));
    batch4Rejects(fn () => batch3Insert('sun_transactions', array_replace($ledger, ['customer_id' => $f['customer']])));
    batch4Rejects(fn () => batch3Insert('sun_transactions', array_replace($ledger, ['business_date' => '2026-09-30'])));
    DB::transaction(function () use ($f, $event, $ledger) {
        DB::table('referral_reward_events')->where('id', $event)->update(['processing_status' => 'Succeeded', 'settled_at' => '2026-09-30']);
        batch3Insert('sun_transactions', $ledger);
        batch3Insert('referral_bonus_days', batch5Bonus($f, $event));
        batch3Insert('sun_transactions', batch6Own($f));
        DB::table('booking_participants')->where('id', $f['participant'])->update(['own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']);
    });
    expect(DB::table('sun_transactions')->count())->toBe(2);
    expect(DB::table('referral_bonus_days')->value('effective_date'))->toBe('2026-09-27');
    expect(DB::table('system_settings')->count())->toBe(0);
});

it('serializes direct financial writers on owner payment allocation and setting locks', function () {
    $f = batch6Fixture();
    config(['database.connections.batch6_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('batch6_writer');
    $writer->statement("SET lock_timeout = '150ms'");
    foreach (['customers' => $f['customer'], 'payments' => $f['payment'], 'sun_redemption_allocations' => $f['allocation']] as $table => $id) {
        DB::beginTransaction();
        try {
            DB::table($table)->where('id', $id)->lockForUpdate()->first();
            try {
                if ($table === 'customers') {
                    $writer->table('sun_transactions')->insert(['id' => (string) Str::uuid()] + batch6Ledger($f));
                } elseif ($table === 'payments') {
                    $writer->table('refunds')->insert(['id' => (string) Str::uuid()] + batch6Refund($f));
                } else {
                    $writer->table('sun_returns')->insert(['id' => (string) Str::uuid()] + batch6Return($f));
                }
                test()->fail('Writer bypassed financial serialization.');
            } catch (QueryException $e) {
                expect($e->errorInfo[0])->toBe('55P03');
            }
        } finally {
            DB::rollBack();
        }
    }
    DB::beginTransaction();
    try {
        DB::statement("SELECT pg_advisory_xact_lock_shared(hashtextextended('tourism.schema.setting.sun_nzd_value',0))");
        try {
            $writer->table('system_settings')->insert(['id' => (string) Str::uuid()] + batch6Setting($f, ['version' => 2, 'effective_from' => '2026-09-20']));
            test()->fail('Setting writer bypassed shared selection lock.');
        } catch (QueryException $e) {
            expect($e->errorInfo[0])->toBe('55P03');
        }
    } finally {
        DB::rollBack();
        DB::purge('batch6_writer');
    }
});

it('rejects missing and forbidden fields for each original award source branch', function (string $type, array $changes) {
    $f = batch6OwnFixture();
    $row = batch6Own($f);
    if ($type === 'referral_travel_reward') {
        $event = batch3Insert('referral_reward_events', batch5Event($f));
        $row = array_replace($row, ['transaction_type' => $type, 'customer_id' => $f['referrer'], 'referral_reward_event_id' => $event]);
    }
    batch4Rejects(fn () => batch3Insert('sun_transactions', array_replace($row, $changes)));
})->with([
    ['own_travel_reward', ['source_participant_id' => null]], ['own_travel_reward', ['source_booking_id' => null]], ['own_travel_reward', ['membership_level_snapshot' => null]], ['own_travel_reward', ['reward_rate' => null]], ['own_travel_reward', ['reward_rate' => -1]], ['own_travel_reward', ['reward_rule_version' => null]], ['own_travel_reward', ['sun_value_snapshot' => '1']], ['own_travel_reward', ['signed_suns' => -1]],
    ['referral_travel_reward', ['referral_reward_event_id' => null]], ['referral_travel_reward', ['source_participant_id' => null]], ['referral_travel_reward', ['reward_rate' => null]], ['referral_travel_reward', ['nzd_amount_snapshot' => '1']], ['referral_travel_reward', ['signed_suns' => -1]],
]);

it('rejects missing forbidden nonfinite and negative redemption fields', function (array $changes, string $state) {
    $f = batch6Fixture();
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Redemption($f, $changes)), $state);
})->with([
    [['source_booking_id' => null], '23514'], [['sun_value_snapshot' => null], '23514'], [['setting_version_id' => null], '23514'], [['nzd_amount_snapshot' => null], '23514'], [['reward_rate' => 1], '23514'], [['signed_suns' => 1], '23514'], [['sun_value_snapshot' => 'NaN'], '23514'], [['sun_value_snapshot' => 'Infinity'], '22003'], [['sun_value_snapshot' => '0'], '23514'], [['nzd_amount_snapshot' => '-1'], '23514'], [['nzd_amount_snapshot' => 'NaN'], '23514'], [['setting_version_id' => '00000000-0000-0000-0000-000000000001'], '23503'],
]);

it('rejects missing and forbidden return posting fields', function (array $changes) {
    $f = batch6Fixture();
    $return = batch3Insert('sun_returns', batch6Return($f));
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6ReturnLedger($f, $return, $changes)));
})->with([
    [['sun_return_id' => null]], [['original_redemption_id' => null]], [['source_participant_id' => null]], [['setting_version_id' => null]], [['sun_value_snapshot' => null]], [['reward_rule_version' => 'v1']], [['signed_suns' => -1]],
]);

it('keeps ledger SUM wider than int32 and rejects self-referential corrections', function () {
    $f = batch3Fixture();
    batch6Adjust($f, ['signed_suns' => 2147483647]);
    batch6Adjust($f, ['signed_suns' => 2147483647]);
    expect((string) DB::table('sun_transactions')->sum('signed_suns'))->toBe('4294967294');
    $id = (string) Str::uuid();
    batch4Rejects(fn () => DB::table('sun_transactions')->insert(['id' => $id] + batch6Ledger($f, ['correction_of_transaction_id' => $id])));
    batch4Rejects(fn () => batch6Adjust($f, ['correction_of_transaction_id' => '00000000-0000-0000-0000-000000000001']), '23503');
});

it('cannot reuse a pre-existing audit or forge its transaction marker for a new adjustment', function () {
    $f = batch3Fixture();
    $id = (string) Str::uuid();
    $row = batch6Ledger($f);
    batch3Insert('audit_logs', ['entity_type' => 'SunTransaction', 'entity_id' => $id, 'action' => 'adjust', 'after_values' => json_encode(['customer_id' => $row['customer_id'], 'signed_suns' => $row['signed_suns'], 'correction_of_transaction_id' => null, '_schema_xact_id' => 'fake']), 'performed_by' => $f['operator'], 'actor_kind' => 'Operator', 'performed_at' => '2026-09-13', 'reason' => $row['reason'], 'operation_key' => $row['operation_key']]);
    batch4Rejects(fn () => DB::table('sun_transactions')->insert(['id' => $id] + $row));
    expect(DB::table('audit_logs')->value('after_values'))->not->toContain('fake');
});

it('rejects incomplete financial writes on actual COMMIT and rolls back their rows', function () {
    $f = batch6Fixture();
    DB::beginTransaction();
    $id = batch3Insert('sun_transactions', batch6Redemption($f));
    try {
        DB::commit();
        test()->fail('Deferred missing-allocation guard did not run on COMMIT.');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe('23514');
    } finally {
        DB::disconnect();
        DB::reconnect();
    }
    expect(DB::table('sun_transactions')->where('id', $id)->exists())->toBeFalse();
});

it('requires return audit and optional cash links to match the affected booking and participant', function () {
    $f = batch6Fixture();
    $other = batch6Fixture();
    $refund = batch3Insert('refunds', batch6Refund($other));
    batch4Rejects(fn () => batch3Insert('sun_returns', batch6Return($f, ['refund_id' => $refund])));
    batch4Rejects(fn () => batch3Insert('sun_returns', batch6Return($f, ['cancellation_audit_id' => $other['audit']])));
    foreach (['original_allocation_id', 'cancellation_audit_id', 'confirmed_by', 'refund_id'] as $column) {
        batch4Rejects(fn () => batch3Insert('sun_returns', batch6Return($f, [$column => '00000000-0000-0000-0000-000000000001'])), '23503');
    }
    $refund = batch3Insert('refunds', batch6Refund($f, ['confirmed_cash_refund_amount' => '0']));
    $id = batch3Insert('sun_returns', batch6Return($f, ['refund_id' => $refund]));
    expect(DB::table('sun_returns')->where('id', $id)->value('refund_id'))->toBe($refund);
});

it('caps all unresolved return reservations even when a new operation key is supplied', function () {
    $f = batch6Fixture();
    batch3Insert('sun_returns', batch6Return($f, ['return_suns' => 2]));
    $f['operation'] = 'another-explicit-operation';
    $f['audit'] = batch3Insert('audit_logs', ['entity_type' => 'Booking', 'entity_id' => $f['booking'], 'action' => 'cancel', 'performed_by' => $f['operator'], 'actor_kind' => 'Operator', 'performed_at' => '2026-09-15', 'reason' => 'Further independent return', 'operation_key' => $f['operation']]);
    batch4Rejects(fn () => batch3Insert('sun_returns', batch6Return($f, ['return_suns' => 2])));
    batch3Insert('sun_returns', batch6Return($f));
    expect(DB::table('sun_returns')->sum('return_suns'))->toBe(3);
});

it('does not create awards for ineligible or unresolved decisions and permits explicit no-award settlement', function () {
    $f = batch5Fixture();
    DB::table('booking_participants')->where('id', $f['participant'])->update(['own_eligibility_outcome' => 'PendingDecision']);
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Own($f)));
    DB::table('booking_participants')->where('id', $f['participant'])->update(['own_eligibility_outcome' => 'Ineligible', 'own_calculated_suns' => 0, 'own_outcome_reason' => 'Explicit no-award evidence', 'own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']);
    batch4Rejects(fn () => batch3Insert('sun_transactions', batch6Own($f)));
    expect(DB::table('sun_transactions')->count())->toBe(0);
    expect(DB::table('booking_participants')->value('settlement_status'))->toBe('Succeeded');
});

it('preserves settled financial history when travel evidence is explicitly corrected', function () {
    $f = batch6OwnFixture();
    DB::transaction(function () use ($f) {
        batch3Insert('sun_transactions', batch6Own($f));
        DB::table('booking_participants')->where('id', $f['participant'])->update(['own_settled_at' => '2026-09-30', 'settlement_status' => 'Succeeded']);
    });
    $fact = DB::table('travel_day_facts')->where('participant_id', $f['participant'])->where('travel_date', '2026-09-27')->value('id');
    batch4Correct('travel_day_facts', $fact, ['validity_status' => 'Invalid', 'correction_reference' => 'audited-fact-correction'], $f['operator']);
    DB::table('booking_participants')->where('id', $f['participant'])->update(['last_settlement_error' => 'Historical fact corrected; adjustment requires separate approval']);
    expect(DB::table('sun_transactions')->value('signed_suns'))->toBe(2);
    expect(DB::table('sun_transactions')->value('business_date'))->toBe('2026-09-27');
});

it('uses supplied immutable reward decisions without calculating current rates or eligibility', function () {
    $f = batch5Fixture();
    DB::table('booking_participants')->where('id', $f['participant'])->update(['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'VIP', 'membership_snapshot_at' => '2026-09-27', 'snapshot_qualification_source' => 'rolling', 'own_reward_rate' => 7, 'own_reward_rule_version' => 'supplied-rule', 'own_qualifying_travel_days' => 2, 'own_calculated_suns' => 9, 'own_eligibility_outcome' => 'Eligible']);
    batch3Insert('sun_transactions', batch6Own($f, ['membership_level_snapshot' => 'VIP', 'reward_rate' => 7, 'reward_rule_version' => 'supplied-rule', 'signed_suns' => 9]));
    // The service must validate its rule/rate computation and eligibility before posting.
    expect(DB::table('sun_transactions')->value('signed_suns'))->toBe(9);
    expect(DB::table('system_settings')->count())->toBe(0);
    expect(DB::table('membership_history')->count())->toBe(0);
});

it('rejects cross-booking allocation at creation and mismatched original value or monetary totals', function () {
    $f = batch6Fixture();
    $other = batch3Fixture();
    foreach ([['participant_id' => $other['participant']], ['sun_value_snapshot' => '0.500000', 'sun_discount_amount' => '1.50'], ['suns_used' => 2, 'sun_discount_amount' => '0.67']] as $changes) {
        batch4Rejects(function () use ($f, $changes) {
            $debit = batch3Insert('sun_transactions', batch6Redemption($f));
            batch3Insert('sun_redemption_allocations', batch6Allocation($f, array_replace(['redemption_transaction_id' => $debit], $changes)));
        });
    }
    batch4Rejects(fn () => DB::table('booking_participants')->where('id', $f['participant'])->update(['tour_fee_amount' => '1.00']));
    foreach (['redemption_transaction_id', 'participant_id', 'setting_version_id'] as $column) {
        batch4Rejects(fn () => batch3Insert('sun_redemption_allocations', batch6Allocation($f, [$column => '00000000-0000-0000-0000-000000000001'])), '23503');
    }
    $row = DB::table('sun_redemption_allocations')->where('id', $f['allocation'])->first();
    batch4Rejects(fn () => batch3Insert('sun_redemption_allocations', array_diff_key((array) $row, ['id' => true])), '23505');
});
