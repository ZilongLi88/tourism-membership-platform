<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Application\OperationKeys;
use App\Support\Services\ApplicationError;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ApplicationFoundation as Foundation;

uses()->group('a0-phase-c');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Foundation tests require isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    $this->withoutVite();
    Route::middleware('web')->group(function () {
        foreach (['public', 'member', 'admin'] as $portal) {
            $route = Route::get('/'.$portal.'/_c/preview', fn () => Inertia::render('foundation-preview', ['layout' => $portal]));
            if ($portal !== 'public') {
                $route->middleware('portal:'.$portal);
            }
        }
        Route::get('/member/_c/intent', fn (Request $request) => Inertia::render('foundation-preview', [
            'layout' => 'member', 'operation_key' => app(OperationKeys::class)->issue($request, 'foundation.preview'),
        ]))->middleware('portal:member');
        Route::get('/member/_c/fail', fn () => throw new ApplicationError('registration_evidence_requires_review'))->middleware('portal:member');
    });
});

it('renders guest shared data without any identity or domain data', function () {
    $this->get('/public/_c/preview')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('foundation-preview')->where('layout', 'public')
        ->where('auth', ['authenticated' => false, 'principal' => null])->where('status', null)->where('applicationError', null)
        ->missing('bookings')->missing('membership')->missing('suns')->missing('notifications')->missing('customer')->missing('operator'));
});

it('shares only the resolved account type and portal without owner IDs or models', function (string $type, string $portal) {
    $account = Foundation::account($type);
    $this->actingAs($account);
    $response = $this->get('/'.$portal.'/_c/preview')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('foundation-preview')->where('auth', ['authenticated' => true, 'principal' => ['type' => $type, 'portal' => $portal]]));
    $response->assertDontSee($account->id)->assertDontSee($account->{$type.'_id'})->assertDontSee('test-only-unused-hash');
})->with([['customer', 'member'], ['operator', 'admin']]);

it('keeps wrong portal and disabled accounts refused before page data exposure', function () {
    $account = Foundation::account();
    $this->actingAs($account)->get('/admin/_c/preview')->assertForbidden()->assertDontSee($account->id);
    DB::table('auth_accounts')->where('id', $account->id)->update(['disabled_at' => now()]);
    $this->get('/member/_c/preview')->assertRedirect('/login');
});

it('shares only server-defined generic status messages', function (string $code, string $kind) {
    $this->withSession(['application_status' => $code])->get('/public/_c/preview')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('status.kind', $kind)->has('status.message'));
})->with([['completed', 'success'], ['information', 'info'], ['attention', 'warning'], ['failed', 'error']]);

it('does not echo arbitrary status payloads or optional contact information', function () {
    $this->withSession(['application_status' => ['kind' => 'success', 'message' => 'canary-secret']])->get('/public/_c/preview')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('status', null))->assertDontSee('canary-secret');
});

it('leaves operation keys as explicit page/form props rather than global identity', function () {
    $this->actingAs(Foundation::account());
    $this->get('/member/_c/intent')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('operation_key')->missing('auth.operation_key')->missing('auth.account_id'));
    $this->get('/member/_c/preview')->assertInertia(fn (AssertableInertia $page) => $page->missing('operation_key'));
});

it('preserves the Phase B review error boundary instead of rendering raw internals', function () {
    $this->actingAs(Foundation::account())->getJson('/member/_c/fail')
        ->assertStatus(409)->assertJsonPath('error.code', 'review_required')->assertDontSee('registration_evidence_requires_review');
});

it('renders terminal errors with only redacted outcome props and the real HTTP status', function () {
    Route::middleware('web')->get('/public/_c/unexpected', fn () => throw new RuntimeException('canary-secret SQL'));
    $this->withHeader('X-Inertia-Version', app(HandleInertiaRequests::class)->version(request()));
    $this->withHeader('X-Inertia', 'true')->get('/public/_c/unexpected')
        ->assertStatus(500)->assertJsonPath('component', 'application-error')
        ->assertJsonPath('props.outcome.code', 'internal_error')
        ->assertJsonMissingPath('props.auth')->assertJsonMissingPath('props.customer')
        ->assertDontSee('canary-secret')->assertDontSee('SQL');
});
