<?php

use App\Queries\Admin\MembershipAdminRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation as Portal;

uses()->group('a6-2');
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-04T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->customer = Customers::account();
    $this->base = '/admin/customers/'.$this->customer->customer_id;
    $this->actingAs($this->operator);
});
afterEach(fn () => CarbonImmutable::setTestNow());
function a62Props($test, string $path): array
{
    return $test->get($path)->assertOk()->viewData('page')['props'];
}
function a62Grant($test): array
{
    return ['operation_key' => a62Props($test, $test->base.'/membership/manage')['operations']['grant'], 'start_date' => '2026-10-04', 'historical_evidence' => 'Verified original historical register', 'reason' => 'Ordinary first grant'];
}
function a62Import($test): array
{
    return ['operation_key' => a62Props($test, $test->base.'/history/import')['operation_key'], 'reason' => 'Verified archive', 'facts' => [['source_namespace' => 'archive', 'record_id' => 'page-1', 'travel_date' => '2026-09-01', 'source_type' => 'historical_import', 'evidence' => 'Checked original register', 'participant_id' => null]]];
}

it('projects authoritative threshold and manual overlap without GET writes', function () {
    Portal::travelDays($this->customer->customer_id, 11);
    $page = a62Props($this, $this->base.'/membership/manage');
    expect($page['membership']['effective_level'])->toBe('Normal')->and($page['membership']['qualifying_days'])->toBe(11);
    Portal::grant($this->customer->customer_id);
    $page = a62Props($this, $this->base.'/membership/manage');
    expect($page['membership']['rolling_level'])->toBe('Normal')->and($page['membership']['effective_level'])->toBe('VIP')->and($page['operations']['grant'])->toBeNull();
    expect(DB::table('membership_history')->count())->toBe(0);
});
it('grants once with D plus one protection fixed exclusive expiry and stable replay', function () {
    $input = a62Grant($this);
    $this->post($this->base.'/manual-vip', $input)->assertRedirect($this->base.'/membership/manage');
    $original = DB::table('manual_vip_grants')->first();
    $audits = DB::table('audit_logs')->count();
    $this->post($this->base.'/manual-vip', $input)->assertRedirect();
    expect(DB::table('manual_vip_grants')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe($audits);
    $page = a62Props($this, $this->base.'/membership/manage');
    expect($page['grants']['items'][0]['protected_from'])->toBe('2026-10-05')->and($page['grants']['items'][0]['stored_start'])->toBe('2026-10-04')->and($page['grants']['items'][0]['exclusive_expiry'])->toBe('2027-10-04')->and($page['membership']['effective_level'])->toBe('Normal');
    CarbonImmutable::setTestNow('2026-10-04T11:00:00Z');
    expect(a62Props($this, $this->base.'/membership/manage')['membership']['effective_level'])->toBe('VIP');
    $this->postJson($this->base.'/manual-vip', array_replace($input, ['reason' => 'Changed']))->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    expect(DB::table('manual_vip_grants')->first())->toEqual($original)->and(DB::table('sun_transactions')->count())->toBe(0);
});
it('preserves previously authorized D and scheduled exclusive expiry', function () {
    $id = Portal::grant($this->customer->customer_id);
    $page = a62Props($this, $this->base.'/membership/manage');
    expect($page['grants']['items'][0]['protected_from'])->toBe('2026-01-01');
    CarbonImmutable::setTestNow('2026-12-31T10:59:59Z');
    expect(a62Props($this, $this->base.'/membership/manage')['membership']['effective_level'])->toBe('VIP');
    CarbonImmutable::setTestNow('2026-12-31T11:00:00Z');
    $page = a62Props($this, $this->base.'/membership/manage');
    expect($page['membership']['effective_level'])->toBe('Normal');
    $key = $page['grants']['items'][0]['operation_key'];
    $this->post($this->base.'/manual-vip/'.$id.'/evaluate-expiry', ['operation_key' => $key])->assertRedirect($this->base.'/membership/manage');
    $before = DB::table('audit_logs')->count();
    $this->post($this->base.'/manual-vip/'.$id.'/evaluate-expiry', ['operation_key' => $key])->assertRedirect($this->base.'/membership/manage');
    expect(DB::table('audit_logs')->count())->toBe($before)->and(DB::table('audit_logs')->where('action', 'manual-vip.expiry-evaluated')->count())->toBe(1);
});
it('refuses backdating repeat grants extension and revocation', function () {
    $input = a62Grant($this);
    $this->postJson($this->base.'/manual-vip', array_replace($input, ['start_date' => '2026-10-03']))->assertStatus(409);
    $this->postJson($this->base.'/manual-vip', $input + ['expires_at' => '2030-01-01'])->assertStatus(422);
    $second = a62Grant($this);
    $this->post($this->base.'/manual-vip', $input)->assertRedirect();
    $this->postJson($this->base.'/manual-vip', $second)->assertStatus(409);
    $id = DB::table('manual_vip_grants')->value('id');
    $this->patch($this->base.'/manual-vip/'.$id, [])->assertStatus(405);
    $this->post($this->base.'/manual-vip/'.$id.'/revoke', [])->assertNotFound();
});
it('reevaluates current membership with audit and replay but no reward backfill', function () {
    Portal::travelDays($this->customer->customer_id, 12);
    Portal::suns($this->customer->customer_id, 7);
    $ledger = DB::table('sun_transactions')->get()->toJson();
    $input = ['operation_key' => a62Props($this, $this->base.'/membership/manage')['operations']['reevaluate'], 'reason' => 'Current review'];
    $this->post($this->base.'/membership/reevaluate', $input)->assertRedirect();
    $before = DB::table('audit_logs')->count();
    $this->post($this->base.'/membership/reevaluate', $input)->assertRedirect();
    expect(DB::table('audit_logs')->count())->toBe($before)->and(DB::table('sun_transactions')->get()->toJson())->toBe($ledger)->and(DB::table('membership_history')->value('new_level'))->toBe('VIP');
});
it('refuses wrong capability and Customer sessions on reads and mutations', function () {
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Guide']);
    foreach ([$this->base.'/membership/manage', $this->base.'/history/import', '/admin/settings'] as $path) {
        $this->get($path)->assertForbidden();
    }
    $this->postJson($this->base.'/manual-vip', [])->assertForbidden();
    $this->postJson('/admin/settings/sun-value', [])->assertForbidden();
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->actingAs($this->customer)->get('/admin/settings')->assertForbidden();
    $this->postJson($this->base.'/membership/reevaluate', [])->assertForbidden();
});
it('binds mutation keys to action target and current session', function () {
    $input = a62Grant($this);
    $other = Customers::account();
    $this->postJson('/admin/customers/'.$other->customer_id.'/manual-vip', $input)->assertStatus(422);
    $this->postJson($this->base.'/membership/reevaluate', ['operation_key' => $input['operation_key'], 'reason' => 'Wrong action'])->assertStatus(422);
    $this->postJson($this->base.'/manual-vip', array_replace($input, ['operation_key' => (string) Str::uuid()]))->assertStatus(422);
    $this->postJson($this->base.'/manual-vip', $input + ['customer_id' => $other->customer_id])->assertStatus(422);
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->postJson($this->base.'/manual-vip', $input)->assertStatus(422);
    expect(DB::table('manual_vip_grants')->count())->toBe(0);
});
it('appends only allowlisted exact sun values with immutable history and audit replay', function () {
    $page = a62Props($this, '/admin/settings');
    expect($page['current'])->toBeNull();
    $input = ['operation_key' => $page['operation_key'], 'value' => '1.00', 'reason' => 'Initial baseline'];
    $this->post('/admin/settings/sun-value', $input)->assertRedirect('/admin/settings');
    $before = DB::table('system_settings')->first();
    $audits = DB::table('audit_logs')->count();
    $this->post('/admin/settings/sun-value', $input)->assertRedirect();
    expect(DB::table('audit_logs')->count())->toBe($audits);
    $this->postJson('/admin/settings/sun-value', array_replace($input, ['value' => '2.00']))->assertStatus(409);
    CarbonImmutable::setTestNow('2026-10-04T00:01:00Z');
    $page = a62Props($this, '/admin/settings');
    $this->post('/admin/settings/sun-value', ['operation_key' => $page['operation_key'], 'value' => '1.234567', 'reason' => 'Approved new version'])->assertRedirect();
    $page = a62Props($this, '/admin/settings');
    expect($page['current']['value'])->toBe('1.234567')->and($page['current']['version'])->toBe(2)->and(DB::table('system_settings')->where('id', $before->id)->first())->toEqual($before);
    expect(DB::table('audit_logs')->where('action', 'sun-value.changed')->count())->toBe(2)->and(DB::table('sun_transactions')->count())->toBe(0);
});
it('rejects invalid settings values and unauthorized setting fields', function (mixed $value) {
    $key = a62Props($this, '/admin/settings')['operation_key'];
    $this->postJson('/admin/settings/sun-value', ['operation_key' => $key, 'value' => $value, 'reason' => 'Invalid value'])->assertStatus(422);
    expect(DB::table('system_settings')->count())->toBe(0);
})->with(['0', '-1', '1.1234567', '1000000', '1e2', 1.1]);
it('requires initial baseline and refuses unknown keys and arbitrary effective times', function () {
    $input = ['operation_key' => a62Props($this, '/admin/settings')['operation_key'], 'value' => '2', 'reason' => 'No baseline'];
    $this->postJson('/admin/settings/sun-value', $input)->assertStatus(409);
    $this->postJson('/admin/settings/unknown', $input)->assertNotFound();
    $this->postJson('/admin/settings/sun-value', array_replace($input, ['value' => '1', 'setting_key' => 'vip_threshold']))->assertStatus(422);
    $this->postJson('/admin/settings/sun-value', array_replace($input, ['value' => '1', 'effective_from' => '2020-01-01']))->assertStatus(422);
});
it('imports verified bounded history with source and operation replay and no retrospective rewards', function () {
    $input = a62Import($this);
    $this->post($this->base.'/history/import', $input)->assertRedirect($this->base.'/travel');
    $fact = DB::table('travel_day_facts')->first();
    $audits = DB::table('audit_logs')->count();
    $this->post($this->base.'/history/import', $input)->assertRedirect();
    expect(DB::table('travel_day_facts')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe($audits);
    $input['facts'][0]['evidence'] = 'Changed';
    $this->postJson($this->base.'/history/import', $input)->assertStatus(409);
    expect(DB::table('travel_day_facts')->first())->toEqual($fact)->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0);
});
it('refuses unverified unsupported future and cross-Customer imports', function () {
    $input = a62Import($this);
    $input['facts'][0]['source_type'] = 'system_trip';
    $this->postJson($this->base.'/history/import', $input)->assertStatus(422);
    $input = a62Import($this);
    $input['facts'][0]['evidence'] = '';
    $this->postJson($this->base.'/history/import', $input)->assertStatus(422);
    $input = a62Import($this);
    $input['facts'][0]['travel_date'] = '2027-01-01';
    $this->postJson($this->base.'/history/import', $input)->assertStatus(422);
    $input = a62Import($this);
    $other = Customers::account();
    $booking = Portal::booking($other->customer_id);
    $input['facts'][0]['participant_id'] = DB::table('booking_participants')->where('booking_id', $booking)->value('id');
    $this->postJson($this->base.'/history/import', $input)->assertStatus(409);
    expect(DB::table('travel_day_facts')->count())->toBe(0);
});
it('corrects only bounded canonical evidence preserving source audit history and posted ledger', function () {
    $input = a62Import($this);
    $this->post($this->base.'/history/import', $input)->assertRedirect();
    $fact = DB::table('travel_day_facts')->first();
    Portal::suns($this->customer->customer_id, 8);
    $ledger = DB::table('sun_transactions')->get()->toJson();
    $page = a62Props($this, $this->base.'/history/'.$fact->id.'/edit');
    $change = ['operation_key' => $page['operation_key'], 'travel_date' => '2026-09-02', 'participant_id' => null, 'validity_status' => 'Valid', 'evidence' => 'Verified original date', 'reason' => 'Clerical correction'];
    $this->patch($this->base.'/history/'.$fact->id, $change)->assertRedirect();
    $audits = DB::table('audit_logs')->count();
    $this->patch($this->base.'/history/'.$fact->id, $change)->assertRedirect();
    expect(DB::table('audit_logs')->count())->toBe($audits);
    $after = DB::table('travel_day_facts')->first();
    expect($after->id)->toBe($fact->id)->and($after->source_key)->toBe($fact->source_key)->and($after->travel_date)->toBe('2026-09-02')->and(DB::table('sun_transactions')->get()->toJson())->toBe($ledger);
    $page = a62Props($this, $this->base.'/history/'.$fact->id.'/edit');
    expect($page['fact']['corrections'][0]['before']->travel_date)->toBe('2026-09-01')->and($page['fact']['corrections'][0]['after']->travel_date)->toBe('2026-09-02');
    $this->patchJson($this->base.'/history/'.$fact->id, $change + ['source_key' => 'replacement'])->assertStatus(422);
    $other = Customers::account();
    $this->get('/admin/customers/'.$other->customer_id.'/history/'.$fact->id.'/edit')->assertNotFound();
    $this->patchJson('/admin/customers/'.$other->customer_id.'/history/'.$fact->id, $change)->assertNotFound();
});
it('enforces CSRF on every Admin mutation and never accepts GET commands', function () {
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    foreach ([$this->base.'/manual-vip', $this->base.'/membership/reevaluate', $this->base.'/history/import', '/admin/settings/sun-value'] as $path) {
        $this->post($path, [])->assertStatus(419);
    }
    $this->post($this->base.'/manual-vip/'.Str::uuid().'/evaluate-expiry', [])->assertStatus(419);
    $this->patch($this->base.'/history/'.Str::uuid(), [])->assertStatus(419);
    $this->get('/admin/settings/sun-value')->assertStatus(405);
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('manual_vip_grants')->count())->toBe(0);
});
it('rolls back an Admin setting when service audit persistence fails and redacts the error', function () {
    $input = ['operation_key' => a62Props($this, '/admin/settings')['operation_key'], 'value' => '1', 'reason' => 'Baseline'];
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "audit_logs"')) {
            throw new RuntimeException('canary-private-audit');
        }
    });
    $this->postJson('/admin/settings/sun-value', $input)->assertStatus(500)->assertDontSee('canary-private-audit');
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});
it('bounds import batches and rejects missing review evidence without writes', function () {
    $input = a62Import($this);
    $input['facts'] = array_fill(0, 501, $input['facts'][0]);
    $this->postJson($this->base.'/history/import', $input)->assertStatus(422);
    $input = a62Import($this);
    unset($input['reason']);
    $this->postJson($this->base.'/history/import', $input)->assertStatus(422);
    expect(DB::table('travel_day_facts')->count())->toBe(0);
});
it('protects other participant history and rejects conflicting correction replay', function () {
    $input = a62Import($this);
    $this->post($this->base.'/history/import', $input)->assertRedirect($this->base.'/travel');
    $fact = DB::table('travel_day_facts')->first();
    $path = $this->base.'/history/'.$fact->id;
    $page = a62Props($this, $path.'/edit');
    $change = ['operation_key' => $page['operation_key'], 'travel_date' => '2026-09-02', 'participant_id' => null, 'validity_status' => 'Invalid', 'evidence' => 'Verified duplicate fact', 'reason' => 'Review correction'];
    $other = Customers::account();
    $booking = Portal::booking($other->customer_id);
    $participant = DB::table('booking_participants')->where('booking_id', $booking)->value('id');
    $this->patchJson($path, array_replace($change, ['participant_id' => $participant]))->assertStatus(409);
    $this->patch($path, $change)->assertRedirect($path.'/edit');
    $this->patchJson($path, array_replace($change, ['travel_date' => '2026-09-03']))->assertStatus(409);
    expect(DB::table('travel_day_facts')->value('travel_date'))->toBe('2026-09-02')->and(DB::table('booking_participants')->where('id', $participant)->value('customer_id'))->toBe($other->customer_id);
});

it('shows a setting immediately within the same fractional second and bounds read projections', function () {
    CarbonImmutable::setTestNow('2026-10-04T00:00:00.123456Z');
    $input = ['operation_key' => a62Props($this, '/admin/settings')['operation_key'], 'value' => '1', 'reason' => 'Initial baseline'];
    $this->post('/admin/settings/sun-value', $input)->assertRedirect('/admin/settings');
    CarbonImmutable::setTestNow('2026-10-04T00:00:00.223456Z');
    $page = a62Props($this, '/admin/settings');
    expect($page['current']['value'])->toBe('1.000000')->and($page['versions']['pagination']['total'])->toBe(1);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $projection = app(MembershipAdminRead::class)->membership($this->customer->customer_id, CarbonImmutable::now(), 1);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBeLessThanOrEqual(8)->and($projection['grants']['items'])->toBe([]);
    $safe = json_encode($projection, JSON_THROW_ON_ERROR);
    expect($safe)->not->toContain('password', 'remember_token', 'auth_account_id', 'recovery', 'otp');
});
