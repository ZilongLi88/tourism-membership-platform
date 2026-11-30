<?php

use App\Queries\Member\ActivitiesRead;
use App\Queries\Member\InboxRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CommunityFoundation as Community;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation as Portal;

require_once __DIR__.'/../../Support/ApplicationFoundation.php';

uses()->group('a5-3');
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-03T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->account = Customers::account(['email' => 'private@example.test']);
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
});
afterEach(fn () => CarbonImmutable::setTestNow());
function communityKey($test, string $id): string
{
    $key = '';
    $test->get('/member/notifications/'.$id)->assertOk()->assertInertia(function (Assert $p) use (&$key) {
        $p->where('operation_key', function ($value) use (&$key) {
            $key = $value;

            return is_string($value);
        });
    });

    return $key;
}

it('shows Published activities without treating current VIP as registration authority', function (bool $vip) {
    $id = Community::activity();
    Community::activity('Draft');
    Community::activity('Archived');
    if ($vip) {
        Portal::grant($this->account->customer_id);
    }
    $this->actingAs($this->account)->get('/member/activities')->assertOk()->assertInertia(fn (Assert $p) => $p->has('activities.items', 1)
        ->where('activities.items.0.id', $id)->where('membership.effective_level', $vip ? 'VIP' : 'Normal')
        ->where('activities.items.0.own_registration', null)->where('activities.items.0.capacity.remaining', 20)->missing('can_register'));
    $this->post('/member/activities/'.$id)->assertStatus(405);
})->with([true, false]);

it('preserves own archived confirmation snapshot after current membership downgrades', function () {
    $id = Community::activity('Archived', $this->account->customer_id);
    $foreign = Community::activity('Archived', Customers::account()->customer_id);
    $this->actingAs($this->account)->get('/member/activities?group=history')->assertInertia(fn (Assert $p) => $p->has('activities.items', 1)
        ->where('membership.effective_level', 'Normal')->where('activities.items.0.publication_status', 'Archived')
        ->where('activities.items.0.own_registration.confirmed_membership_level', 'VIP'));
    $this->get('/member/activities/'.$id)->assertInertia(fn (Assert $p) => $p->where('activity.own_registration.status', 'Confirmed')
        ->where('activity.starts_at.label', '2035年1月15日 09:00 NZDT')->missing('activity.own_registration.customer_id')->missing('activity.created_by'));
    $this->get('/member/activities/'.$foreign)->assertNotFound();
    $this->get('/member/activities/'.Str::uuid())->assertNotFound();
});

it('exposes only safe own notification presentation regardless of processing status', function () {
    $id = Community::notice($this->account->customer_id, processing: 'Failed');
    Community::notice(Customers::account()->customer_id);
    $this->actingAs($this->account)->get('/member/notifications?customer_id=spoof')->assertOk()->assertInertia(fn (Assert $p) => $p->has('inbox.items', 1)
        ->where('inbox.items.0.id', $id)->where('inbox.items.0.title', '会员资格更新')->where('inbox.items.0.read_at', null)
        ->missing('inbox.items.0.payload')->missing('inbox.items.0.delivery_status')->missing('inbox.items.0.last_error')->missing('operation_key'))
        ->assertDontSee('PRIVATE')->assertDontSee('unsafe.example')->assertDontSee('private@example.test');
    expect(DB::table('notifications')->where('id', $id)->value('read_at'))->toBeNull();
});

it('marks through S9 with stable replay while leaving processing metadata and transport untouched', function () {
    config(['services.resend.key' => 'test-present-no-authority']);
    $id = Community::notice($this->account->customer_id, processing: 'Failed');
    $this->actingAs($this->account);
    $key = communityKey($this, $id);
    $before = DB::table('notifications')->where('id', $id)->first();
    $this->patch('/member/notifications/'.$id.'/read', ['operation_key' => $key, 'customer_id' => Str::uuid()])->assertRedirect('/member/notifications/'.$id);
    $at = DB::table('notifications')->where('id', $id)->value('read_at');
    $audit = DB::table('audit_logs')->count();
    $this->patch('/member/notifications/'.$id.'/read', ['operation_key' => $key])->assertRedirect();
    expect(DB::table('notifications')->where('id', $id)->value('read_at'))->toBe($at)->not->toBeNull();
    expect(DB::table('audit_logs')->count())->toBe($audit);
    $after = DB::table('notifications')->where('id', $id)->first();
    foreach (['delivery_status', 'attempt_count', 'last_error', 'payload', 'delivered_at'] as $field) {
        expect($after->$field)->toBe($before->$field);
    }
    $this->get('/member/notifications/'.$id)->assertInertia(fn (Assert $p) => $p->where('operation_key', null));
    $this->get('/member/notifications?filter=unread')->assertInertia(fn (Assert $p) => $p->has('inbox.items', 0));
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('hides foreign recipients and rejects forged cross-target and missing operation keys', function () {
    $own = Community::notice($this->account->customer_id);
    $otherOwn = Community::notice($this->account->customer_id);
    $foreign = Community::notice(Customers::account()->customer_id);
    $this->actingAs($this->account);
    $key = communityKey($this, $own);
    foreach ([$foreign, (string) Str::uuid()] as $id) {
        $this->get('/member/notifications/'.$id)->assertNotFound();
        $this->patch('/member/notifications/'.$id.'/read', ['operation_key' => $key])->assertNotFound();
    }
    foreach ([$key, (string) Str::uuid(), null] as $key) {
        $this->patchJson('/member/notifications/'.$otherOwn.'/read', ['operation_key' => $key])->assertUnprocessable();
    }
    $this->get('/member/notifications/'.$own.'/read')->assertStatus(405);
});

it('paginates own notifications and uses a neutral unknown-type fallback', function () {
    for ($i = 0; $i < 3; $i++) {
        Community::notice($this->account->customer_id, 'private-future-type');
    }
    $this->actingAs($this->account)->get('/member/notifications?per_page=2')->assertInertia(fn (Assert $p) => $p->has('inbox.items', 2)
        ->where('inbox.pagination.total', 3)->where('inbox.items.0.title', '站内通知'))->assertDontSee('private-future-type');
    $this->get('/member/notifications?per_page=2&page=2')->assertInertia(fn (Assert $p) => $p->has('inbox.items', 1));
    $this->getJson('/member/notifications?per_page=51')->assertUnprocessable();
});

it('requires Customer portal and preserves wrong-account sessions', function (string $path) {
    $this->get($path)->assertRedirect('/login');
    $operator = ApplicationFoundation::account('operator');
    $this->actingAs($operator)->get($path)->assertForbidden();
    $this->assertAuthenticatedAs($operator);
})->with(['/member/activities', '/member/notifications']);

it('keeps Activity and inbox query counts bounded without business mutations', function () {
    for ($i = 0; $i < 8; $i++) {
        Community::activity('Archived', $this->account->customer_id);
        Community::notice($this->account->customer_id);
    }
    foreach ([1, 8] as $size) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ActivitiesRead::class)->page($this->account->customer_id, 'history', CarbonImmutable::now(), $size, 1);
        app(InboxRead::class)->page($this->account->customer_id, 'all', $size, 1);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        expect(count($queries))->toBe(4);
        foreach ($queries as $q) {
            expect(strtolower(ltrim($q['query'])))->toStartWith('select');
        }
    }
});

it('keeps markRead CSRF protected and rejects a key from another authenticated account', function () {
    $id = Community::notice($this->account->customer_id);
    $other = Customers::account();
    $otherId = Community::notice($other->customer_id);
    $this->actingAs($other);
    $foreignKey = communityKey($this, $otherId);
    session()->flush(); // Persist the new browser state before the cookie-backed next request.
    session()->save();
    $this->actingAs($this->account);
    $this->patchJson('/member/notifications/'.$id.'/read', ['operation_key' => $foreignKey])->assertUnprocessable();
    $key = communityKey($this, $id);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->patch('/member/notifications/'.$id.'/read', ['operation_key' => $key])->assertStatus(419);
    expect(DB::table('notifications')->where('id', $id)->value('read_at'))->toBeNull();
    session()->put('_token', 'community-csrf');
    session()->save();
    $this->patch('/member/notifications/'.$id.'/read', ['operation_key' => $key, '_token' => 'community-csrf'])->assertRedirect();
});
