<?php

use App\Enums\ActivityPublicationStatus;
use App\Models\VipActivity;
use App\Services\ActivityService;
use App\Support\Services\BusinessDate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('s8-amendment');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S8 amendment requires isolated PostgreSQL.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->admin = s8Insert('operators', ['display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->customer = s8Insert('customers', ['display_name' => 'Registered member', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->activity = s8Insert('vip_activities', ['title' => 'Gathering', 'starts_at' => '2026-10-01', 'capacity' => 2, 'publication_status' => 'Published', 'created_by' => $this->admin]);
});

afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

function s8Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s8Registration(array $changes = []): array
{
    return array_replace(['activity_id' => test()->activity, 'customer_id' => test()->customer, 'registration_status' => 'Confirmed',
        'registered_at' => '2026-09-01', 'confirmed_at' => '2026-09-20T03:00Z', 'membership_level_snapshot' => 'VIP',
        'qualification_source_snapshot' => 'rolling', 'qualifying_days_snapshot' => 12, 'qualification_rule_version' => 'rolling-v1',
        'confirmation_operation_key' => (string) Str::uuid()], $changes);
}

function s8Grant(string $authorized = '2026-09-18T01:00Z', string $start = '2026-09-19'): string
{
    return s8Insert('manual_vip_grants', ['customer_id' => test()->customer, 'granted_by' => test()->admin, 'granted_at' => $authorized,
        'effective_from' => BusinessDate::parse($start)->midnightUtc(), 'expires_at' => BusinessDate::parse($start)->shiftMonths(12)->midnightUtc(),
        'reason' => 'Explicit evidence', 'source_key' => (string) Str::uuid()]);
}

function s8Withdraw(string $grant, ?string $effective = null, bool $audit = true): void
{
    DB::table('manual_vip_grants')->where('id', $grant)->update(['revoked_at' => '2026-09-20T01:00Z', 'revoked_by' => test()->admin, 'revocation_reason' => 'Authorized withdrawal']);
    if ($audit) {
        s8Insert('audit_logs', ['entity_type' => 'ManualVipGrant', 'entity_id' => $grant, 'action' => 'manual-vip.withdrawal', 'actor_kind' => 'Operator',
            'performed_by' => test()->admin, 'performed_at' => '2026-09-20T01:00Z', 'operation_key' => (string) Str::uuid(), 'reason' => 'Authorized',
            'after_values' => json_encode(['revoked_at' => '2026-09-20T01:00Z', 'effective_business_date' => $effective, 'authorization_reference' => 'approved/date'])]);
    }
}

function s8Rejects(Closure $write, string $state = '23514'): void
{
    try {
        DB::transaction($write);
        test()->fail('Invalid write accepted.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0])->toBe($state);
    }
}

it('captures Manual VIP by Auckland date with same-day and explicit boundaries', function (string $authorized, string $start, bool $withdraw, ?string $effective, string $instant, bool $valid) {
    $grant = s8Grant($authorized, $start);
    if ($withdraw) {
        s8Withdraw($grant, $effective);
    }
    $row = s8Registration(['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant, 'qualifying_days_snapshot' => null, 'confirmed_at' => $instant]);
    if ($valid) {
        $id = DB::transaction(fn () => s8Insert('vip_activity_registrations', $row));
        expect(DB::table('vip_activity_registrations')->where('id', $id)->value('manual_grant_id_snapshot'))->toBe($grant);
    } else {
        s8Rejects(fn () => s8Insert('vip_activity_registrations', $row));
        expect(DB::table('vip_activity_registrations')->count())->toBe(0);
    }
})->with([
    'preauthorized start D' => ['2026-09-19T01:00Z', '2026-09-20', false, null, '2026-09-19T12:00Z', true],
    'authorized D waits' => ['2026-09-20T01:00Z', '2026-09-20', false, null, '2026-09-20T03:00Z', false],
    'authorized D protects D+1' => ['2026-09-20T01:00Z', '2026-09-20', false, null, '2026-09-20T12:00Z', true],
    'withdrawn D still protects D' => ['2026-09-18T01:00Z', '2026-09-19', true, null, '2026-09-20T03:00Z', true],
    'withdrawn D stops D+1' => ['2026-09-18T01:00Z', '2026-09-19', true, null, '2026-09-20T12:00Z', false],
    'explicit withdrawal D' => ['2026-09-18T01:00Z', '2026-09-19', true, '2026-09-20', '2026-09-20T03:00Z', false],
    'explicit later withdrawal' => ['2026-09-18T01:00Z', '2026-09-19', true, '2026-09-23', '2026-09-21T03:00Z', true],
    'expiry exclusive' => ['2025-09-19T01:00Z', '2025-09-20', false, null, '2026-09-19T12:00Z', false],
    'before expiry' => ['2025-09-19T01:00Z', '2025-09-20', false, null, '2026-09-19T11:59:59Z', true],
]);

it('refuses missing withdrawal authority and wrong-owner references', function () {
    $grant = s8Grant();
    $other = s8Insert('customers', ['display_name' => 'Other']);
    s8Rejects(fn () => s8Insert('vip_activity_registrations', s8Registration(['customer_id' => $other, 'qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant])), '23503');
    s8Withdraw($grant, audit: false);
    s8Rejects(fn () => s8Insert('vip_activity_registrations', s8Registration(['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant])));
});

it('rechecks same-transaction grant changes at actual commit and rolls back invalid capture', function () {
    $grant = s8Grant();
    $db = DB::connection();
    $db->beginTransaction();
    s8Insert('vip_activity_registrations', s8Registration(['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant]));
    s8Withdraw($grant, '2026-09-20');
    try {
        $db->commit();
        test()->fail('Invalid capture committed.');
    } catch (PDOException $e) {
        expect($e->errorInfo[0])->toBe('23514');
    } finally {
        DB::purge('pgsql_runtime');
    }
    expect(DB::table('vip_activity_registrations')->count())->toBe(0)
        ->and(DB::table('manual_vip_grants')->where('id', $grant)->value('revoked_at'))->toBeNull()
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('allows same-day withdrawal within capture transaction and preserves historical snapshots afterwards', function () {
    $grant = s8Grant();
    $id = DB::transaction(function () use ($grant) {
        $id = s8Insert('vip_activity_registrations', s8Registration(['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant]));
        s8Withdraw($grant);

        return $id;
    });
    $before = DB::table('vip_activity_registrations')->where('id', $id)->first();
    DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => 'Archived']);
    DB::table('vip_activity_registrations')->where('id', $id)->update(['updated_at' => '2028-01-01']);
    $after = DB::table('vip_activity_registrations')->where('id', $id)->first();
    expect($after->registration_status)->toBe('Confirmed')->and($after->confirmed_at)->toBe($before->confirmed_at)
        ->and($after->manual_grant_id_snapshot)->toBe($grant);
    s8Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $id)->update(['confirmed_at' => '2026-09-21']));
    s8Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $id)->delete(), '42501');
});

it('accepts eligible Published capture then archives without cancelling or releasing confirmed places', function () {
    $id = s8Insert('vip_activity_registrations', s8Registration());
    $before = DB::table('vip_activity_registrations')->where('id', $id)->first();
    $activity = VipActivity::findOrFail($this->activity);
    $activity->publication_status = ActivityPublicationStatus::Archived;
    $activity->save();
    expect($activity->fresh()->publication_status)->toBe(ActivityPublicationStatus::Archived)
        ->and(VipActivity::published()->whereKey($this->activity)->exists())->toBeFalse()
        ->and(DB::table('vip_activity_registrations')->where('id', $id)->first())->toEqual($before)
        ->and(DB::table('vip_activity_registrations')->where('registration_status', 'Confirmed')->count())->toBe(1)
        ->and(DB::table('vip_activities')->value('capacity'))->toBe(2);
    $other = s8Insert('customers', ['display_name' => 'Second member']);
    s8Rejects(fn () => s8Insert('vip_activity_registrations', s8Registration(['customer_id' => $other])));
    s8Rejects(fn () => s8Insert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $other, 'registration_status' => 'Pending', 'registered_at' => '2026-09-20']));
});

it('refuses confirmation of a pending registration after archive without deleting pending history', function () {
    $id = s8Insert('vip_activity_registrations', ['activity_id' => $this->activity, 'customer_id' => $this->customer, 'registration_status' => 'Pending', 'registered_at' => '2026-09-01']);
    DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => 'Archived']);
    s8Rejects(fn () => DB::table('vip_activity_registrations')->where('id', $id)->update(array_diff_key(s8Registration(), array_flip(['activity_id', 'customer_id', 'registered_at']))));
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('registration_status'))->toBe('Pending');
});

it('serializes archive against admission on the existing activity row', function () {
    config(['database.connections.s8_competitor' => config('database.connections.pgsql_runtime')]);
    $writer = DB::connection('s8_competitor');
    $writer->statement("SET lock_timeout = '150ms'");
    DB::beginTransaction();
    try {
        DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => 'Archived']);
        try {
            $writer->table('vip_activity_registrations')->insert(['id' => (string) Str::uuid()] + s8Registration());
            test()->fail('Admission did not wait for archive.');
        } catch (QueryException $e) {
            expect($e->errorInfo[0])->toBe('55P03');
        }
        DB::commit();
        try {
            $writer->table('vip_activity_registrations')->insert(['id' => (string) Str::uuid()] + s8Registration());
            test()->fail('Archived admission accepted.');
        } catch (QueryException $e) {
            expect($e->errorInfo[0])->toBe('23514');
        }
    } finally {
        if (DB::transactionLevel()) {
            DB::rollBack();
        }
        DB::purge('s8_competitor');
    }
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
});

it('preserves old statuses and exact enum domain within the approved post-A7 business inventory', function () {
    foreach (['Draft', 'Published', 'Cancelled', 'Archived'] as $status) {
        DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => $status]);
        expect(VipActivity::findOrFail($this->activity)->publication_status->value)->toBe($status);
    }
    expect(array_column(ActivityPublicationStatus::cases(), 'value'))->toBe(['Draft', 'Published', 'Cancelled', 'Archived']);
    s8Rejects(fn () => DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => 'Unknown']));
    preg_match_all('/^Table (\w+) \{/m', file_get_contents(base_path('tests/Fixtures/Contracts/business-table-inventory.dbml')), $tables);
    expect($tables[1])->toHaveCount(23)->and(DB::table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $tables[1])->count())->toBe(343);
    // Approved Phase C adds bounded staff cancellation without changing compatibility guards.
    expect(method_exists(ActivityService::class, 'confirmRegistration'))->toBeTrue();
    expect(method_exists(ActivityService::class, 'cancelRegistration'))->toBeTrue();
});

it('retains invoker helper permissions and both capture triggers without runtime DDL powers', function () {
    $role = config('schema-privileges.runtime_role');
    foreach (['guard_activity_registration_snapshot()', 'validate_activity_grant_capture()'] as $function) {
        $row = DB::selectOne('SELECT prosecdef, pg_get_userbyid(proowner) AS owner, has_function_privilege(?,oid,\'EXECUTE\') AS executable FROM pg_proc WHERE oid=?::regprocedure', [$role, 'public.'.$function]);
        expect($row->prosecdef)->toBeFalse()->and($row->owner)->toBe(config('schema-privileges.owner_role'))->and($row->executable)->toBeFalse();
    }
    expect(DB::selectOne("SELECT has_function_privilege(current_user,'daily_membership.manual_vip_covers_date(uuid,date)','EXECUTE') AS allowed")->allowed)->toBeTrue();
    $triggers = DB::select("SELECT tgname,tgdeferrable,tginitdeferred FROM pg_trigger WHERE tgname IN ('trg_activity_registration_timed_grant','ct_activity_registration_grant') ORDER BY tgname");
    expect($triggers)->toHaveCount(2)->and($triggers[0]->tgdeferrable)->toBeTrue()->and($triggers[0]->tginitdeferred)->toBeTrue()->and($triggers[1]->tgdeferrable)->toBeFalse();
    s8Rejects(fn () => DB::statement('ALTER TABLE vip_activities DISABLE TRIGGER ALL'), '42501');
    s8Rejects(fn () => DB::statement('CREATE TABLE public.s8_forbidden(id integer)'), '42501');
});

it('rolls back and rebuilds both additive amendments preserving existing rows and refusing lossy archive rollback', function () {
    DB::setDefaultConnection('pgsql');
    $archiveMigration = require database_path('migrations/2026_09_28_090051_add_activity_archived_status.php');
    DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => 'Archived']);
    expect(fn () => $archiveMigration->down())->toThrow(RuntimeException::class, 'Refusing archive rollback');
    // Fixture restoration only, not an authorized unarchive business workflow.
    DB::table('vip_activities')->where('id', $this->activity)->update(['publication_status' => 'Published']);
    $before = DB::table('vip_activities')->where('id', $this->activity)->first();
    // Remove empty A7 pricing plus both S8 amendments to reach the original S7 boundary.
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--force' => true, '--step' => 3])->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(49);
    expect(DB::selectOne("SELECT pg_get_functiondef('public.validate_activity_grant_capture()'::regprocedure) AS definition")->definition)->toContain('grant_row.revoked_at <= NEW.confirmed_at');
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    expect(DB::table('migrations')->count())->toBe(52)->and(DB::table('vip_activities')->where('id', $this->activity)->first())->toEqual($before);
    expect(DB::selectOne("SELECT pg_get_functiondef('public.validate_activity_grant_capture()'::regprocedure) AS definition")->definition)->toContain('daily_membership.manual_vip_covers_date');
});

it('preserves a pre-amendment same-day capture without rewriting or revalidating its immutable evidence', function () {
    DB::setDefaultConnection('pgsql');
    $migration = require database_path('migrations/2026_09_28_090050_amend_activity_manual_vip_business_date_guard.php');
    $migration->down();
    DB::setDefaultConnection('pgsql_runtime');
    $grant = s8Grant('2026-09-20T01:00Z', '2026-09-20');
    $id = s8Insert('vip_activity_registrations', s8Registration(['qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant]));
    $before = DB::table('vip_activity_registrations')->where('id', $id)->first();
    DB::setDefaultConnection('pgsql');
    $migration->up();
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::table('vip_activity_registrations')->where('id', $id)->first())->toEqual($before);
    DB::table('vip_activity_registrations')->where('id', $id)->update(['updated_at' => '2028-01-01']);
    expect(DB::table('vip_activity_registrations')->where('id', $id)->value('confirmed_at'))->toBe($before->confirmed_at);
    // A fresh capture for that same date is now rejected, without invalidating the old capture.
    $activity = s8Insert('vip_activities', ['title' => 'Another gathering', 'starts_at' => '2026-10-01', 'capacity' => 1, 'publication_status' => 'Published', 'created_by' => $this->admin]);
    s8Rejects(fn () => s8Insert('vip_activity_registrations', s8Registration(['activity_id' => $activity, 'qualification_source_snapshot' => 'manual_grant', 'manual_grant_id_snapshot' => $grant])));
});
