<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;
use Tests\Support\CommunityFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation;

require_once __DIR__.'/../../Support/ApplicationFoundation.php';

function a132Evidence(): array
{
    $snapshot = [];
    foreach (['bookings', 'booking_participants', 'payments', 'refunds', 'travel_day_facts', 'sun_transactions', 'vip_activity_registrations', 'notifications', 'audit_logs'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $snapshot;
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated testing database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1']);
    CarbonImmutable::setTestNow('2026-10-19T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->a = CustomerLoginFoundation::account(['display_name' => 'Acceptance A', 'member_status' => 'Active']);
    $this->b = CustomerLoginFoundation::account(['display_name' => 'PRIVATE Acceptance B', 'phone' => '+64215550199', 'member_status' => 'Active']);
    $this->booking = MemberPortalFoundation::booking($this->b->customer_id);
    MemberPortalFoundation::payment($this->booking, $this->b->customer_id);
    MemberPortalFoundation::travelDays($this->b->customer_id, 2);
    MemberPortalFoundation::suns($this->b->customer_id, 7);
    MemberPortalFoundation::grant($this->b->customer_id);
    $this->activity = CommunityFoundation::activity('Archived', $this->b->customer_id);
    $this->notice = CommunityFoundation::notice($this->b->customer_id);
    $this->actingAs($this->a);
    Http::preventStrayRequests();
    Mail::fake();
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('keeps an entire foreign financial travel and community graph private and unchanged', function () {
    $before = a132Evidence();
    foreach (['/member/trips/'.$this->booking, '/member/activities/'.$this->activity, '/member/notifications/'.$this->notice] as $path) {
        $this->get($path)->assertNotFound()->assertDontSee('PRIVATE Acceptance B');
    }
    foreach (['/member/profile', '/member/trips', '/member/membership', '/member/suns', '/member/activities?group=history', '/member/notifications'] as $path) {
        $separator = str_contains($path, '?') ? '&' : '?';
        $response = $this->get($path.$separator.'customer_id='.$this->b->customer_id)->assertOk();
        $props = json_encode($response->viewData('page')['props']);
        expect($props)->not->toContain('PRIVATE Acceptance B', $this->booking, $this->notice, $this->activity);
    }
    $this->patch('/member/notifications/'.$this->notice.'/read', ['customer_id' => $this->b->customer_id])->assertNotFound();
    expect(a132Evidence())->toBe($before);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

it('refuses cross-module Admin mutations with valid CSRF without changing any business evidence', function () {
    $participant = DB::table('booking_participants')->where('booking_id', $this->booking)->first();
    $departure = DB::table('bookings')->where('id', $this->booking)->value('departure_id');
    $before = a132Evidence();
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    session()->put('_token', 'acceptance-csrf');
    session()->save();
    foreach (['/admin/bookings/'.$this->booking.'/payments', '/admin/departures/'.$departure.'/travel/participants/'.$participant->id.'/settle', '/admin/activities/'.$this->activity.'/archive'] as $path) {
        $this->post($path, ['_token' => 'acceptance-csrf'])->assertForbidden();
    }
    foreach (['/admin/bookings/'.$this->booking.'/financials', '/admin/departures/'.$departure.'/travel', '/admin/inbox'] as $path) {
        $this->get($path)->assertForbidden();
    }
    expect(a132Evidence())->toBe($before);
});

it('rejects cross-principal notification intents and missing or invalid CSRF independently', function () {
    $own = CommunityFoundation::notice($this->a->customer_id);
    $key = $this->get('/member/notifications/'.$own)->assertOk()->viewData('page')['props']['operation_key'];
    $before = a132Evidence();
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    session()->put('_token', 'acceptance-csrf');
    session()->save();
    foreach ([[], ['_token' => 'wrong']] as $csrf) {
        $this->patch('/member/notifications/'.$own.'/read', $csrf + ['operation_key' => $key])->assertStatus(419);
    }
    session()->forget('password_hash_web');
    session()->save();
    $this->actingAs($this->b);
    $this->patchJson('/member/notifications/'.$this->notice.'/read', ['_token' => 'acceptance-csrf', 'operation_key' => $key])->assertUnprocessable();
    expect(a132Evidence())->toBe($before);
});

it('rejects negative browser fixture reset without explicit testing authority before connecting', function (string $environment, string $flag) {
    $process = new Process([PHP_BINARY, base_path('tests/Support/seed-a13-negative-browser.php')], base_path(), [
        'APP_ENV' => $environment, 'A13_NEGATIVE_FIXTURE' => $flag, 'DB_HOST' => '/unavailable-test-host',
    ]);
    $process->run();
    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toBe("A13 negative setup requires explicit testing fixture authority.\n");
})->with([['production', '1'], ['local', '1'], ['testing', '0']]);
