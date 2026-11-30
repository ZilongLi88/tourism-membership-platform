<?php

use App\Queries\Admin\ActivityRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\EnforcedFoundationCsrf;

function a111Form($t, string $path): array
{
    return $t->get($path)->assertOk()->viewData('page')['props'];
}
function a111Send($t, string $path, array $input = [])
{
    $v = a111Form($t, $path);

    return $t->post($path === '/admin/activities/create' ? '/admin/activities' : $path, ['operation_key' => $v['operation_key']] + $input);
}
function a111Fields(array $extra = []): array
{
    return array_replace(['title' => '海边茶聚', 'description' => null, 'location' => '奥克兰', 'capacity' => 1, 'starts_at' => '2026-11-01T10:00', 'ends_at' => null], $extra);
}
function a111Create($t): string
{
    a111Send($t, '/admin/activities/create', a111Fields())->assertRedirect();

    return DB::table('vip_activities')->value('id');
}
function a111Customer($t, array $extra = [], int $days = 12): string
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $id] + array_replace(['display_name' => 'VIP 客户', 'registered_at' => '2026-01-01', 'registration_source' => 'verified', 'member_status' => 'Active'], $extra));
    for ($d = 1; $d <= $days; $d++) {
        DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $id, 'travel_date' => sprintf('2026-09-%02d', $d), 'source_type' => 'historical_import', 'source_reference' => 'verified manifest', 'source_key' => (string) Str::uuid(), 'source_note' => 'verified history', 'imported_at' => '2026-09-20', 'verified_by' => $t->operator->operator_id, 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
    }

    return $id;
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated test database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-16T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator);
});
afterEach(fn () => CarbonImmutable::setTestNow());
it('creates nullable-end draft and replays original identity without duplicate audit', function () {
    $v = a111Form($this, '/admin/activities/create');
    $data = ['operation_key' => $v['operation_key']] + a111Fields();
    $first = $this->post('/admin/activities', $data)->assertRedirect();
    $this->post('/admin/activities', $data)->assertRedirect($first->headers->get('Location'));
    expect(DB::table('vip_activities')->count())->toBe(1)->and(DB::table('vip_activities')->value('ends_at'))->toBeNull()->and(DB::table('audit_logs')->where('action', 'activity.created')->count())->toBe(1);
    $this->post('/admin/activities', array_replace($data, ['title' => 'changed']))->assertSessionHas('application_error.code', 'idempotency_conflict');
});
it('publishes amends archives with preserved registrations and capacity', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/amend', a111Fields(['title' => '修改活动', 'reason' => '核实资料']))->assertRedirect();
    a111Send($this, $base.'/publish')->assertRedirect();
    $c = a111Customer($this);
    a111Send($this, $base.'/customers/'.$c.'/confirm')->assertRedirect();
    $before = DB::table('vip_activity_registrations')->first();
    a111Send($this, $base.'/archive', ['reason' => '不再接受报名'])->assertRedirect();
    $v = a111Form($this, $base);
    expect($v['activity']['status'])->toBe('Archived')->and($v['activity']['confirmed'])->toBe(1)->and($v['activity']['remaining'])->toBe(0)->and(DB::table('vip_activity_registrations')->first())->toEqual($before);
    a111Send($this, $base.'/customers/'.a111Customer($this).'/confirm')->assertSessionHasErrors('_form');
});
it('refuses stale amendment without overwriting current catalog', function () {
    $id = a111Create($this);
    $path = '/admin/activities/'.$id.'/amend';
    $old = a111Form($this, $path);
    a111Send($this, $path, a111Fields(['title' => 'new', 'reason' => 'new evidence']))->assertRedirect();
    $this->post($path, ['operation_key' => $old['operation_key']] + a111Fields(['reason' => 'stale']))->assertSessionHasErrors('_form');
    expect(DB::table('vip_activities')->value('title'))->toBe('new');
});
it('confirms exact eligible customer once and sends one in-app notice', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    $path = $base.'/customers/'.$c.'/confirm';
    $v = a111Form($this, $path);
    $data = ['operation_key' => $v['operation_key']];
    $this->post($path, $data)->assertRedirect();
    $this->post($path, $data)->assertRedirect();
    a111Send($this, $path)->assertRedirect();
    expect(DB::table('vip_activity_registrations')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'activity.registration-confirmed')->count())->toBe(1);
    $n = DB::table('notifications')->where('notification_type', 'activity.registration-confirmed')->get();
    expect($n)->toHaveCount(1)->and($n[0]->recipient_customer_id)->toBe($c)->and(json_decode($n[0]->payload)->channel)->toBe('in_app');
});
it('refuses ineligible customers despite forged eligibility input', function (string $kind) {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this, $kind === 'inactive' ? ['member_status' => 'Inactive'] : ($kind === 'guest' ? ['registered_at' => null, 'registration_source' => null, 'member_status' => null] : []), $kind === 'normal' ? 0 : 12);
    $path = $base.'/customers/'.$c.'/confirm';
    $v = a111Form($this, $path);
    $this->post($path, ['operation_key' => $v['operation_key'], 'vip' => true])->assertSessionHasErrors('_form');
    $this->post($path, ['operation_key' => $v['operation_key']])->assertSessionHasErrors('_form');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
})->with(['normal', 'inactive', 'guest']);
it('counts only confirmed and releases one place through auditable cancellation replay', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    $other = a111Customer($this);
    DB::table('vip_activity_registrations')->insert(['id' => (string) Str::uuid(), 'activity_id' => $id, 'customer_id' => $other, 'registration_status' => 'Pending', 'registered_at' => '2026-10-01']);
    a111Send($this, $base.'/customers/'.$c.'/confirm')->assertRedirect();
    a111Send($this, $base.'/customers/'.$other.'/confirm')->assertSessionHasErrors('_form');
    $r = DB::table('vip_activity_registrations')->where('customer_id', $c)->first();
    $path = $base.'/registrations/'.$r->id.'/cancel';
    $v = a111Form($this, $path);
    $data = ['operation_key' => $v['operation_key'], 'reason' => '客户联系取消'];
    $this->post($path, $data)->assertRedirect();
    CarbonImmutable::setTestNow('2026-11-02');
    $this->post($path, $data)->assertRedirect();
    $after = DB::table('vip_activity_registrations')->where('id', $r->id)->first();
    expect($after->registration_status)->toBe('Cancelled')->and($after->confirmed_at)->toBe($r->confirmed_at)->and(a111Form($this, $base)['activity']['remaining'])->toBe(1)->and(DB::table('audit_logs')->where('action', 'activity.registration-cancelled')->count())->toBe(1)->and(DB::table('notifications')->where('notification_type', 'activity.registration-cancelled')->count())->toBe(1);
});
it('refuses cancellation at and after exact start', function (string $at) {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    a111Send($this, $base.'/customers/'.$c.'/confirm');
    $r = DB::table('vip_activity_registrations')->value('id');
    $path = $base.'/registrations/'.$r.'/cancel';
    $v = a111Form($this, $path);
    CarbonImmutable::setTestNow($at);
    $this->post($path, ['operation_key' => $v['operation_key'], 'reason' => 'too late'])->assertSessionHasErrors('_form');
    expect(DB::table('vip_activity_registrations')->value('registration_status'))->toBe('Confirmed');
})->with(['2026-11-01T10:00:00+13:00', '2026-11-01T10:00:00.000001+13:00']);
it('binds operation keys to activity and customer and scopes foreign registration', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    $other = a111Customer($this);
    $v = a111Form($this, $base.'/customers/'.$c.'/confirm');
    $this->post($base.'/customers/'.$other.'/confirm', ['operation_key' => $v['operation_key']])->assertSessionHasErrors('operation_key');
    a111Send($this, $base.'/customers/'.$c.'/confirm');
    $r = DB::table('vip_activity_registrations')->value('id');
    $fake = (string) Str::uuid();
    $this->get('/admin/activities/'.$fake.'/registrations/'.$r.'/cancel')->assertNotFound();
    $v = a111Form($this, $base.'/publish');
    $this->post('/admin/activities/'.$fake.'/publish', ['operation_key' => $v['operation_key']])->assertNotFound();
});
it('denies customer and unauthenticated admin surfaces and has no member cancellation', function () {
    $id = a111Create($this);
    $this->actingAs(ApplicationFoundation::account());
    $this->get('/admin/activities')->assertForbidden();
    $this->post('/admin/activities', ['operation_key' => (string) Str::uuid()])->assertForbidden();
    $this->post('/admin/activities/'.$id.'/archive', ['operation_key' => (string) Str::uuid(), 'reason' => 'x'])->assertForbidden();
    expect(collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'member/activities') && str_contains($r->uri(), 'cancel')))->toHaveCount(0);
    auth()->logout();
    $this->get('/admin/activities')->assertRedirect();
});
it('measures bounded list detail roster reads without private fields', function () {
    $id = a111Create($this);
    $c = a111Customer($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    a111Send($this, $base.'/customers/'.$c.'/confirm');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $read = app(ActivityRead::class);
    $read->page(1, '');
    expect(count(DB::getQueryLog()))->toBe(2);
    DB::flushQueryLog();
    $read->item($read->source($id));
    $rows = $read->roster($id, 1);
    $history = $read->history($id);
    expect($history)->not->toBeEmpty();
    expect(count(DB::getQueryLog()))->toBe(4)->and(json_encode($rows))->not->toContain('password', 'date_of_birth', 'confirmation_operation_key');
    DB::disableQueryLog();
});

it('preserves original timestamp precision on unchanged amendment and refuses rescheduling with confirmed places', function () {
    $id = a111Create($this);
    DB::table('vip_activities')->where('id', $id)->update(['starts_at' => '2026-11-01T10:00:25.123456+13:00']);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    a111Send($this, $base.'/customers/'.$c.'/confirm');
    a111Send($this, $base.'/amend', a111Fields(['title' => 'Updated title', 'reason' => 'spelling']))->assertSessionHasNoErrors();
    expect(CarbonImmutable::parse(DB::table('vip_activities')->value('starts_at'))->format('s.u'))->toBe('25.123456');
    a111Send($this, $base.'/amend', a111Fields(['starts_at' => '2026-11-02T10:00', 'reason' => 'move']))->assertSessionHasErrors('_form');
    a111Send($this, $base.'/amend', a111Fields(['capacity' => 0, 'reason' => 'reduce']))->assertSessionHasErrors('_form');
});
it('rechecks eligibility after preview and refuses a disabled account', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    $path = $base.'/customers/'.$c.'/confirm';
    $v = a111Form($this, $path);
    DB::table('customers')->where('id', $c)->update(['member_status' => 'Inactive']);
    $this->post($path, ['operation_key' => $v['operation_key']])->assertSessionHasErrors('_form');
    DB::table('customers')->where('id', $c)->update(['member_status' => 'Active']);
    DB::table('auth_accounts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $c, 'password' => 'test-only-hash', 'disabled_at' => '2026-10-01']);
    $this->post($path, ['operation_key' => $v['operation_key']])->assertForbidden();
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
});
it('refuses unregistered Manual VIP and uses confirmation date rather than activity date', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this, ['registered_at' => null, 'registration_source' => null, 'member_status' => null], 0);
    DB::table('manual_vip_grants')->insert(['id' => (string) Str::uuid(), 'customer_id' => $c, 'granted_by' => $this->operator->operator_id, 'granted_at' => '2026-09-01', 'effective_from' => '2026-09-02T00:00:00+12:00', 'expires_at' => '2027-09-02T00:00:00+12:00', 'reason' => 'historical authority', 'source_key' => (string) Str::uuid()]);
    a111Send($this, $base.'/customers/'.$c.'/confirm')->assertSessionHasErrors('_form');
    $vip = a111Customer($this, [], 0);
    DB::table('manual_vip_grants')->insert(['id' => (string) Str::uuid(), 'customer_id' => $vip, 'granted_by' => $this->operator->operator_id, 'granted_at' => '2025-10-31', 'effective_from' => '2025-11-01T00:00:00+13:00', 'expires_at' => '2026-11-01T00:00:00+13:00', 'reason' => 'approved VIP', 'source_key' => (string) Str::uuid()]);
    a111Send($this, $base.'/customers/'.$vip.'/confirm')->assertSessionHasNoErrors();
    expect(DB::table('vip_activity_registrations')->value('customer_id'))->toBe($vip);
});
it('preserves archived confirmation then permits prestart admin cancellation but not reconfirmation', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    a111Send($this, $base.'/customers/'.$c.'/confirm');
    a111Send($this, $base.'/archive', ['reason' => 'closed intake']);
    $r = DB::table('vip_activity_registrations')->value('id');
    a111Send($this, $base.'/registrations/'.$r.'/cancel', ['reason' => 'customer request'])->assertSessionHasNoErrors();
    a111Send($this, $base.'/customers/'.$c.'/confirm')->assertSessionHasErrors('_form');
    expect(a111Form($this, $base)['activity']['confirmed'])->toBe(0)->and(DB::table('vip_activity_registrations')->count())->toBe(1);
});
it('refuses invalid lifecycle and preserves completed publish and archive replay', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    $v = a111Form($this, $base.'/publish');
    $input = ['operation_key' => $v['operation_key']];
    $this->post($base.'/publish', $input)->assertSessionHasNoErrors();
    $this->post($base.'/publish', $input)->assertSessionHasNoErrors();
    a111Send($this, $base.'/publish')->assertSessionHasErrors('_form');
    $v = a111Form($this, $base.'/archive');
    $input = ['operation_key' => $v['operation_key'], 'reason' => 'archive'];
    $this->post($base.'/archive', $input)->assertSessionHasNoErrors();
    $this->post($base.'/archive', $input)->assertSessionHasNoErrors();
    a111Send($this, $base.'/amend', a111Fields(['reason' => 'invalid']))->assertSessionHasErrors('_form');
    expect(DB::table('audit_logs')->where('action', 'activity.published')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'activity.archived')->count())->toBe(1);
});
it('enforces csrf on activity mutation', function () {
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $v = a111Form($this, '/admin/activities/create');
    $this->post('/admin/activities', ['operation_key' => $v['operation_key']] + a111Fields())->assertStatus(419);
    expect(DB::table('vip_activities')->count())->toBe(0);
});
it('measures actual mutation query budgets and leaves financial reward domains untouched', function () {
    $counts = [];
    DB::enableQueryLog();
    $v = a111Form($this, '/admin/activities/create');
    DB::flushQueryLog();
    $this->post('/admin/activities', ['operation_key' => $v['operation_key']] + a111Fields())->assertSessionHasNoErrors();
    $counts['create'] = count(DB::getQueryLog());
    $id = DB::table('vip_activities')->value('id');
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    foreach (['confirm', 'cancel', 'archive'] as $action) {
        $path = $action === 'confirm' ? $base.'/customers/'.$c.'/confirm' : ($action === 'cancel' ? $base.'/registrations/'.DB::table('vip_activity_registrations')->value('id').'/cancel' : $base.'/archive');
        $v = a111Form($this, $path);
        DB::flushQueryLog();
        $this->post($path, ['operation_key' => $v['operation_key']] + ($action === 'confirm' ? [] : ['reason' => 'reviewed']))->assertSessionHasNoErrors();
        $counts[$action] = count(DB::getQueryLog());
    }
    DB::disableQueryLog();
    foreach ($counts as $n) {
        expect($n)->toBeLessThan(100);
    }fwrite(STDOUT, 'A11_QUERY_COUNTS '.json_encode($counts).PHP_EOL);
    foreach (['payments', 'refunds', 'sun_transactions', 'referral_reward_events', 'bookings'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('refuses foreign registration under another existing activity and denies every customer action', function () {
    $id = a111Create($this);
    $base = '/admin/activities/'.$id;
    a111Send($this, $base.'/publish');
    $c = a111Customer($this);
    a111Send($this, $base.'/customers/'.$c.'/confirm');
    $r = DB::table('vip_activity_registrations')->value('id');
    $form = a111Form($this, $base.'/registrations/'.$r.'/cancel');
    a111Send($this, '/admin/activities/create', a111Fields(['title' => 'Other activity']));
    $other = DB::table('vip_activities')->where('id', '!=', $id)->value('id');
    $this->post('/admin/activities/'.$other.'/registrations/'.$r.'/cancel', ['operation_key' => $form['operation_key'], 'reason' => 'wrong parent'])->assertNotFound();
    $this->actingAs(ApplicationFoundation::account());
    foreach (['publish', 'amend', 'archive', 'customers/'.$c.'/confirm', 'registrations/'.$r.'/cancel'] as $path) {
        $this->get($base.'/'.$path)->assertForbidden();
        $this->post($base.'/'.$path, ['operation_key' => (string) Str::uuid()])->assertForbidden();
    }
    expect(DB::table('vip_activity_registrations')->value('registration_status'))->toBe('Confirmed');
});
