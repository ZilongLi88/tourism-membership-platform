<?php

use App\Queries\Admin\ActivityRead;
use App\Queries\Member\ActivitiesRead;
use App\Queries\Member\ActivityEligibilityRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CommunityFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation;

require_once __DIR__.'/../../Support/ApplicationFoundation.php';
function a112As($test, $account): void
{
    session()->forget('password_hash_web');
    session()->save();
    $test->actingAs($account);
}
function a112View($t, string $id): array
{
    return $t->get('/member/activities/'.$id)->assertOk()->viewData('page')['props'];
}
function a112Confirm($t, string $id)
{
    $v = a112View($t, $id);

    return $t->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']]);
}
function a112Activity(): string
{
    $id = CommunityFoundation::activity();
    DB::table('vip_activities')->where('id', $id)->update(['starts_at' => '2026-11-01T10:00:00+13:00', 'ends_at' => null, 'capacity' => 1]);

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
    $this->account = CustomerLoginFoundation::account(['display_name' => 'Activity member', 'member_status' => 'Active']);
    a112As($this, $this->account);
    MemberPortalFoundation::grant($this->account->customer_id);
    Http::preventStrayRequests();
    Mail::fake();
});
afterEach(fn () => CarbonImmutable::setTestNow());
it('extends existing list and detail with nullable end and safe confirmed-only capacity', function () {
    $id = a112Activity();
    $other = CustomerLoginFoundation::account(['display_name' => 'PRIVATE OTHER']);
    DB::table('vip_activity_registrations')->insert(['id' => (string) Str::uuid(), 'activity_id' => $id, 'customer_id' => $other->customer_id, 'registration_status' => 'Pending', 'registered_at' => '2026-10-01']);
    $v = $this->get('/member/activities')->assertOk()->viewData('page')['props'];
    expect($v['activities']['items'][0]['ends_at'])->toBeNull()->and($v['activities']['items'][0]['capacity']['remaining'])->toBe(1);
    $v = a112View($this, $id);
    expect($v['activity']['ends_at'])->toBeNull()->and($v['eligible'])->toBeTrue()->and(json_encode($v['activity']))->not->toContain('PRIVATE OTHER', 'customer_id', 'operation_key', 'created_by');
});
it('confirms self and refreshes member admin history and in-app notification without duplicates', function () {
    $id = a112Activity();
    $v = a112View($this, $id);
    $input = ['operation_key' => $v['operation_key']];
    $this->post('/member/activities/'.$id.'/confirm', $input)->assertRedirect('/member/activities/'.$id);
    $this->post('/member/activities/'.$id.'/confirm', $input)->assertSessionHasNoErrors();
    a112Confirm($this, $id)->assertSessionHasNoErrors();
    $v = a112View($this, $id);
    expect($v['activity']['own_registration']['status'])->toBe('Confirmed')->and($v['activity']['capacity']['remaining'])->toBe(0);
    $r = DB::table('vip_activity_registrations')->first();
    expect($r->customer_id)->toBe($this->account->customer_id)->and(DB::table('vip_activity_registrations')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'activity.registration-confirmed')->count())->toBe(1);
    $n = DB::table('notifications')->where('notification_type', 'activity.registration-confirmed')->get();
    expect($n)->toHaveCount(1)->and($n[0]->recipient_customer_id)->toBe($this->account->customer_id)->and(json_decode($n[0]->payload)->channel)->toBe('in_app');
    $inbox = $this->get('/member/notifications')->assertOk()->viewData('page')['props'];
    expect($inbox['inbox']['items'])->toHaveCount(1);
    $history = $this->get('/member/activities?group=history')->assertOk()->viewData('page')['props'];
    expect($history['activities']['items'])->toHaveCount(1);
    $read = app(ActivityRead::class);
    expect($read->item($read->source($id))['confirmed'])->toBe(1)->and($read->roster($id, 1)['items'][0]['customer_id'])->toBe($this->account->customer_id);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});
it('refuses Normal and Inactive VIP without trusting the preview', function (bool $inactive) {
    $id = a112Activity();
    $v = a112View($this, $id);
    expect($v['eligible'])->toBeTrue();
    if ($inactive) {
        DB::table('customers')->where('id', $this->account->customer_id)->update(['member_status' => 'Inactive']);
    } else {
        CarbonImmutable::setTestNow('2027-10-16');
        DB::table('vip_activities')->where('id', $id)->update(['starts_at' => '2027-11-01']);
    }
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertSessionHasErrors('_form');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0)->and(DB::table('notifications')->where('notification_type', 'activity.registration-confirmed')->count())->toBe(0);
})->with([false, true]);
it('refuses forged identity status timestamp and notification authority', function (string $field) {
    $id = a112Activity();
    $v = a112View($this, $id);
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key'], $field => 'forged'])->assertSessionHasErrors('_form');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
})->with(['customer_id', 'membership_level', 'registration_status', 'confirmed_at', 'capacity', 'recipient_customer_id', 'operator_id']);
it('binds issued intent to exact Activity and account', function () {
    $id = a112Activity();
    $second = a112Activity();
    $v = a112View($this, $id);
    $input = ['operation_key' => $v['operation_key']];
    $this->post('/member/activities/'.$second.'/confirm', $input)->assertSessionHasErrors('operation_key');
    $other = CustomerLoginFoundation::account(['display_name' => 'Other member', 'phone' => '+64211234568']);
    a112As($this, $other);
    $this->post('/member/activities/'.$id.'/confirm', $input)->assertSessionHasErrors('operation_key');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
});
it('rejects exhausted capacity after another eligible Customer takes the final place', function () {
    $id = a112Activity();
    $first = a112View($this, $id);
    $other = CustomerLoginFoundation::account(['display_name' => 'Second VIP', 'phone' => '+64211234568', 'member_status' => 'Active']);
    MemberPortalFoundation::grant($other->customer_id);
    a112As($this, $other);
    a112Confirm($this, $id)->assertSessionHasNoErrors();
    a112As($this, $this->account);
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $first['operation_key']])->assertSessionHasErrors('_form');
    expect(DB::table('vip_activity_registrations')->count())->toBe(1)->and(DB::table('notifications')->where('notification_type', 'activity.registration-confirmed')->count())->toBe(1);
});
it('keeps archived and cancelled own history private and has no Customer cancellation endpoint', function () {
    $id = a112Activity();
    a112Confirm($this, $id);
    DB::table('vip_activities')->where('id', $id)->update(['publication_status' => 'Archived']);
    expect(a112View($this, $id)['activity']['own_registration']['status'])->toBe('Confirmed');
    a112Confirm($this, $id)->assertSessionHasNoErrors();
    $other = CustomerLoginFoundation::account(['phone' => '+64211234568']);
    a112As($this, $other);
    $this->get('/member/activities/'.$id)->assertNotFound();
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => (string) Str::uuid()])->assertNotFound();
    a112As($this, $this->account);
    $this->post('/member/activities/'.$id.'/cancel')->assertNotFound();
    expect(collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'member/activities') && str_contains($r->uri(), 'cancel')))->toHaveCount(0);
});
it('blocks new archived Pending confirmation and refuses cancellation resurrection', function () {
    $id = a112Activity();
    $r = (string) Str::uuid();
    DB::table('vip_activity_registrations')->insert(['id' => $r, 'activity_id' => $id, 'customer_id' => $this->account->customer_id, 'registration_status' => 'Pending', 'registered_at' => '2026-10-01']);
    DB::table('vip_activities')->where('id', $id)->update(['publication_status' => 'Archived']);
    a112Confirm($this, $id)->assertSessionHasErrors('_form');
    DB::table('vip_activity_registrations')->where('id', $r)->update(['registration_status' => 'Cancelled']);
    a112Confirm($this, $id)->assertSessionHasErrors('_form');
    expect(a112View($this, $id)['activity']['own_registration']['status'])->toBe('Cancelled');
});
it('preserves private Draft visibility and exact start cutoff', function () {
    $draft = CommunityFoundation::activity('Draft');
    $this->get('/member/activities/'.$draft)->assertNotFound();
    $id = a112Activity();
    $v = a112View($this, $id);
    CarbonImmutable::setTestNow('2026-11-01T10:00:00+13:00');
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertSessionHasErrors('_form');
    expect(DB::table('vip_activity_registrations')->count())->toBe(0);
});
it('preserves portal isolation disabled-account denial csrf and unauthenticated refusal', function () {
    $id = a112Activity();
    $v = a112View($this, $id);
    $this->get('/admin/activities')->assertForbidden();
    $this->post('/admin/activities/'.$id.'/publish', ['operation_key' => $v['operation_key']])->assertForbidden();
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertStatus(419);
    $this->app->bind(PreventRequestForgery::class, PreventRequestForgery::class);
    DB::table('auth_accounts')->where('id', $this->account->id)->update(['disabled_at' => '2026-10-16']);
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertRedirect('/login');
    a112As($this, ApplicationFoundation::account('operator'));
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertForbidden();
    auth()->logout();
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertRedirect('/login');
});
it('measures bounded reads and confirmation with no Activity-specific membership N plus one', function () {
    $id = a112Activity();
    $read = app(ActivitiesRead::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $read->page($this->account->customer_id, 'upcoming', CarbonImmutable::now(), 20, 1);
    app(ActivityEligibilityRead::class)->forCustomer($this->account->customer_id, CarbonImmutable::now());
    expect(count(DB::getQueryLog()))->toBe(7);
    DB::flushQueryLog();
    $read->detail($this->account->customer_id, $id);
    app(ActivityEligibilityRead::class)->forCustomer($this->account->customer_id, CarbonImmutable::now());
    expect(count(DB::getQueryLog()))->toBe(6);
    $v = a112View($this, $id);
    DB::flushQueryLog();
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => $v['operation_key']])->assertSessionHasNoErrors();
    $queries = count(DB::getQueryLog());
    expect($queries)->toBeLessThan(100);
    fwrite(STDOUT, 'A112_CONFIRM_QUERIES '.$queries.PHP_EOL);
    DB::disableQueryLog();
});

it('serializes simultaneous eligible Member confirmations for the last seat', function () {
    $id = a112Activity();
    $other = CustomerLoginFoundation::account(['display_name' => 'Concurrent VIP', 'phone' => '+64211234568', 'member_status' => 'Active']);
    MemberPortalFoundation::grant($other->customer_id);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tourism.source:VipActivity:'.$id]);
    $workers = [];
    try {
        foreach ([$this->account, $other] as $account) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/A11MemberConfirmationWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $worker->setInput(json_encode(['activity' => $id, 'customer' => $account->customer_id, 'account' => $account->id, 'operation' => (string) Str::uuid()]));
            $worker->setTimeout(20);
            $worker->start();
            $workers[] = $worker;
            $deadline = microtime(true) + 10;
            $waiting = false;
            do {
                $pid = json_decode(explode("\n", $worker->getOutput())[0])->pid ?? null;
                if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
                    $waiting = true;
                    break;
                }usleep(10000);
            } while (microtime(true) < $deadline);
            expect($waiting)->toBeTrue('Member worker reached actual database lock barrier');
        }
        $owner->commit();
        $out = [];
        foreach ($workers as $w) {
            $w->wait();
            expect($w->isSuccessful())->toBeTrue($w->getErrorOutput());
            $out[] = trim(explode("\n", trim($w->getOutput()))[1]);
        }
        expect(count(array_filter($out, fn ($v) => $v === 'activity_full')))->toBe(1)->and(count(array_filter($out, fn ($v) => (json_decode($v)->registration_status ?? null) === 'Confirmed')))->toBe(1);
        expect(DB::table('vip_activity_registrations')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'activity.registration-confirmed')->count())->toBe(1)->and(DB::table('notifications')->where('notification_type', 'activity.registration-confirmed')->count())->toBe(1);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }foreach ($workers as $w) {
            if ($w->isRunning()) {
                $w->stop();
            }
        }
    }
});
it('uses Auckland confirmation date at exclusive Manual VIP expiry and preserves prior confirmation', function () {
    $account = CustomerLoginFoundation::account(['display_name' => 'Boundary VIP', 'phone' => '+64211234568', 'member_status' => 'Active', 'registered_at' => '2026-01-01']);
    MemberPortalFoundation::grant($account->customer_id, '2026-10-17T00:00:00+13:00');
    a112As($this, $account);
    $first = a112Activity();
    $second = a112Activity();
    CarbonImmutable::setTestNow('2026-10-16T10:59:59.999999Z');
    a112Confirm($this, $first)->assertSessionHasNoErrors();
    CarbonImmutable::setTestNow('2026-10-16T11:00:00Z');
    expect(a112View($this, $second)['membership']['as_of_date'])->toBe('2026-10-17');
    a112Confirm($this, $second)->assertSessionHasErrors('_form');
    expect(a112View($this, $first)['activity']['own_registration']['confirmed_membership_level'])->toBe('VIP');
});
it('retains Guest Manual VIP history without fabricating self-registration authority', function () {
    $guest = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $guest, 'display_name' => 'Historical Guest']);
    MemberPortalFoundation::grant($guest);
    $id = a112Activity();
    auth()->logout();
    $this->post('/member/activities/'.$id.'/confirm', ['operation_key' => (string) Str::uuid(), 'customer_id' => $guest])->assertRedirect('/login');
    expect(DB::table('auth_accounts')->where('customer_id', $guest)->exists())->toBeFalse()->and(DB::table('customers')->where('id', $guest)->value('registered_at'))->toBeNull()->and(DB::table('vip_activity_registrations')->count())->toBe(0);
});
it('paginates start-only activities stably and preserves past own records', function () {
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
        $ids[] = a112Activity();
    }sort($ids);
    $one = $this->get('/member/activities?per_page=1&page=1')->assertOk()->viewData('page')['props'];
    $two = $this->get('/member/activities?per_page=1&page=2')->assertOk()->viewData('page')['props'];
    expect($one['activities']['items'][0]['id'])->toBe($ids[0])->and($two['activities']['items'][0]['id'])->toBe($ids[1]);
    a112Confirm($this, $ids[0]);
    CarbonImmutable::setTestNow('2026-11-02');
    $history = $this->get('/member/activities?group=history')->assertOk()->viewData('page')['props'];
    expect($history['activities']['items'][0]['ends_at'])->toBeNull()->and($history['activities']['items'][0]['id'])->toBe($ids[0]);
});
