<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuthAccount;
use App\Models\Customer;
use App\Support\Application\AuthorizationBoundary;
use App\Support\Application\ErrorOutcomes;
use App\Support\Application\HttpErrors;
use App\Support\Application\IntendedDestination;
use App\Support\Application\OperationKeys;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\ScopedBindings;
use App\Support\Services\ApplicationError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Tests\Support\ApplicationFoundation as Foundation;
use Tests\Support\ApplicationHttp;
use Tests\Support\FoundationCommandRequest;

require_once __DIR__.'/../../Support/ApplicationHttp.php';

uses()->group('a0-phase-b');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Foundation tests require isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    config(['app.debug' => false]);
    $this->withoutVite();
    Gate::define('foundation.submit', fn (AuthAccount $account) => AccessResponse::allow());
    Gate::define('foundation.owner', fn (AuthAccount $account, string $owner) => app(AuthorizationBoundary::class)->customerOwner(request(), $owner));
    Route::middleware('web')->group(function () {
        Route::match(['GET', 'POST'], '/member/_b/error/{reason}', function (string $reason) {
            throw match ($reason) {
                'validation' => ValidationException::withMessages(['password' => ['canary-secret'], 'title' => ['canary-secret']]),
                'auth' => new AuthenticationException('canary-secret'),
                'forbidden' => new AuthorizationException('canary-secret'),
                'missing' => new ModelNotFoundException('canary-secret'),
                'unexpected' => new RuntimeException('canary-secret'),
                'retry' => a0bQueryError('40001'),
                'constraint' => a0bQueryError('23514'),
                default => new ApplicationError($reason),
            };
        })->name('member.foundation.error');
        Route::get('/member/_b/form', fn () => Inertia::render('welcome'))->name('member.foundation.form');
        Route::get('/admin/_b/form', fn () => response()->noContent())->name('admin.foundation.form');
        Route::get('/member/_b/intent', fn (Request $request) => response()->json(['operation_key' => app(OperationKeys::class)->issue($request, 'foundation.submit')]))->middleware('portal:member');
        Route::post('/member/_b/command', fn (FoundationCommandRequest $request) => response()->json($request->result()))->middleware('portal:member');
        Route::get('/member/_b/owner/{id}', function (Request $request, string $id) {
            $resource = app(ScopedBindings::class)->resolve($request, $id, fn ($principal) => Customer::query()->where('id', $principal->ownerId));
            Gate::authorize('foundation.owner', $resource->getKey());

            return response()->json(['name' => $resource->display_name]);
        })->middleware('portal:member');
        Route::get('/member/_b/policy/{owner}', function (string $owner) {
            Gate::authorize('foundation.owner', $owner);

            return response()->noContent();
        })->middleware('portal:member');
    });
});

function a0bQueryError(string $state): QueryException
{
    $previous = new PDOException('canary-secret');
    $previous->errorInfo = [$state, 1, 'canary-secret'];

    return new QueryException('pgsql', 'select canary-secret', ['canary-secret'], $previous);
}

it('maps explicit failure categories without exposing internal details', function (string $reason, int $status, string $code) {
    ApplicationHttp::outcome($this->getJson('/member/_b/error/'.$reason), $status, $code);
})->with([
    ['validation', 422, 'validation_failed'], ['auth', 401, 'authentication_required'], ['forbidden', 403, 'forbidden'],
    ['missing', 404, 'not_found'], ['activity_full', 409, 'business_rule_refused'], ['positive_capacity_required', 422, 'business_rule_refused'],
    ['idempotency_conflict', 409, 'idempotency_conflict'], ['retry', 503, 'temporarily_unavailable'],
    ['registration_evidence_requires_review', 409, 'review_required'], ['policy_pending', 409, 'policy_unavailable'],
    ['unexpected', 500, 'internal_error'], ['constraint', 500, 'internal_error'], ['unknown_requires_review', 500, 'internal_error'],
]);

it('does not classify review by suffix or missing provenance as public resource absence', function () {
    $mapper = app(ErrorOutcomes::class);
    expect($mapper->from(new ApplicationError('fake_requires_review'))->status)->toBe(500)
        ->and($mapper->from(new ApplicationError('source_not_found'))->status)->toBe(500)
        ->and($mapper->reviewRequired()->code)->toBe('review_required')
        ->and($mapper->reviewRequired()->status)->toBe(409);
});

it('recognizes only allowed concurrency or connection states without adding retries', function () {
    foreach (['40001', '40P01', '08006', '57P01'] as $state) {
        expect(app(ErrorOutcomes::class)->from(a0bQueryError($state))->retryable)->toBeTrue();
    }
    expect(app(ErrorOutcomes::class)->from(a0bQueryError('23505'))->status)->toBe(500);
});

it('logs sanitized diagnostics through Laravel without raw exception or request material', function (bool $debug) {
    config(['app.debug' => $debug]);
    $this->app->instance('env', $debug ? 'local' : 'production');
    Log::spy();
    $response = $this->withSession(['_token' => 'foundation-csrf'])->postJson('/member/_b/error/unexpected', ['_token' => 'foundation-csrf', 'password' => 'canary-secret', 'otp' => 'canary-secret', 'operation_key' => 'canary-secret']);
    ApplicationHttp::outcome($response, 500, 'internal_error');
    Log::shouldHaveReceived('log')->once()->withArgs(function ($level, $message, $context) use ($debug) {
        expect(json_encode([$message, $context]))->not->toContain('canary-secret', 'select ', 'password', 'operation_key')
            ->and($context)->not->toHaveKey('exception')->and(isset($context['trace']))->toBe($debug);

        return $level === 'error' && isset($context['request_id'], $context['file'], $context['line']);
    });
})->with([false, true]);

it('preserves console reporting instead of replacing service or job logging', function () {
    Log::spy();
    expect(app(HttpErrors::class)->report(new RuntimeException('canary-secret'), Request::create('/')))->toBeNull();
    Log::shouldNotHaveReceived('log');
});

it('transports Inertia validation safely without flashing submitted secrets', function () {
    $issued = $this->get('/member/_b/form');
    ApplicationHttp::keepSession($this, $issued);
    $this->withHeader('X-Inertia-Version', app(HandleInertiaRequests::class)->version(request()));
    $this->withHeader('X-Inertia', 'true')->post('/member/_b/error/validation', [
        'password' => 'canary-secret', 'otp' => 'canary-secret', 'operation_key' => 'canary-secret', 'nested' => ['unknown_secret' => 'canary-secret'],
    ])->assertStatus(303)->assertRedirect('/member/_b/form')
        ->assertSessionHasErrors(['password', 'title'])->assertSessionMissing('_old_input');
    $this->get('/member/_b/form')->assertOk()->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('props.applicationError.code', 'validation_failed')->assertJsonPath('props.errors.password', 'Please check this field.');
});

it('transports domain review conflict and retry outcomes without a protocol 409 redirect', function (string $reason, string $code) {
    ApplicationHttp::keepSession($this, $this->get('/member/_b/form'));
    $this->withHeader('X-Inertia', 'true')->post('/member/_b/error/'.$reason)
        ->assertStatus(303)->assertRedirect('/member/_b/form')->assertSessionHas('application_error.code', $code)
        ->assertSessionHasErrors('_form')->assertHeaderMissing('X-Inertia-Location');
})->with([['idempotency_conflict', 'idempotency_conflict'], ['registration_evidence_requires_review', 'review_required'], ['retry', 'temporarily_unavailable']]);

it('ignores unsafe previous URLs and untrusted exception redirect destinations', function () {
    $this->withSession(['_previous' => ['url' => 'https://evil.example/']]);
    $this->post('/member/_b/error/activity_full')->assertStatus(409)->assertHeaderMissing('Location');
    $this->withSession(['_previous' => ['url' => 'http://localhost/admin/_b/form']]);
    $this->post('/member/_b/error/activity_full')->assertStatus(409)->assertHeaderMissing('Location');
});

it('keeps terminal browser errors safe through the Phase C presentation adapter', function () {
    $this->withHeader('X-Inertia-Version', app(HandleInertiaRequests::class)->version(request()));
    $this->withHeader('X-Inertia', 'true')->get('/member/_b/error/unexpected')
        ->assertStatus(500)->assertHeader('X-Inertia', 'true')->assertJsonPath('component', 'application-error')->assertDontSee('canary-secret');
});

it('normalizes transport text and bridges validated intents without mass assigning models', function () {
    $account = Foundation::account();
    $this->actingAs($account);
    $issued = $this->get('/member/_b/intent');
    ApplicationHttp::keepSession($this, $issued);
    $payload = ['operation_key' => $issued->json('operation_key'), 'title' => '  Example  ', 'flag' => false, 'password' => 'canary-secret'];
    $first = $this->postJson('/member/_b/command', $payload)->assertOk()->assertJsonPath('input', ['title' => 'Example', 'flag' => false])
        ->assertJsonPath('same_identity', true)->assertJsonPath('account', $account->id)->assertDontSee('canary-secret');
    $this->postJson('/member/_b/command', $payload)->assertJsonPath('operation', $first->json('operation'));
    expect(Customer::findOrFail($account->customer_id)->display_name)->toBe('Foundation Customer');
});

it('rejects unknown spoof fields and invalid primitive values', function () {
    $this->actingAs(Foundation::account());
    $issued = $this->get('/member/_b/intent');
    ApplicationHttp::keepSession($this, $issued);
    $this->postJson('/member/_b/command', ['operation_key' => $issued->json('operation_key'), 'title' => [], 'flag' => 'arbitrary', 'role' => 'Admin', 'options' => ['label' => 'safe', 'role' => 'Admin']])
        ->assertUnprocessable()->assertJsonValidationErrors(['_form', 'title', 'flag']);
});

it('maps a syntactically valid but unissued key as transport validation', function () {
    $this->actingAs(Foundation::account());
    ApplicationHttp::outcome($this->postJson('/member/_b/command', ['operation_key' => (string) Str::uuid(), 'title' => 'X', 'flag' => true]), 422, 'validation_failed');
});

it('requires an explicit request authorization decision and never honors a role flag', function () {
    $this->actingAs(Foundation::account());
    Gate::define('foundation.submit', fn (AuthAccount $account) => AccessResponse::deny());
    ApplicationHttp::outcome($this->postJson('/member/_b/command', ['role' => 'Admin']), 403, 'forbidden');
});

it('hides existing other Customer and nonexistent UUID through the same scoped query pattern', function () {
    $account = Foundation::account();
    $other = Foundation::account();
    $this->actingAs($account);
    $this->getJson('/member/_b/owner/'.$account->customer_id)->assertOk()->assertJsonPath('name', 'Foundation Customer');
    ApplicationHttp::hidden($this->getJson('/member/_b/owner/'.$other->customer_id), $this->getJson('/member/_b/owner/'.Str::uuid()));
    ApplicationHttp::outcome($this->getJson('/member/_b/owner/not-a-uuid'), 404, 'not_found');
});

it('uses Policy existence hiding independently of ordinary portal refusal', function () {
    $account = Foundation::account();
    $this->actingAs($account);
    $this->getJson('/member/_b/policy/'.$account->customer_id)->assertNoContent();
    ApplicationHttp::outcome($this->getJson('/member/_b/policy/'.Str::uuid()), 404, 'not_found');
    $this->actingAs(Foundation::account('operator'));
    ApplicationHttp::outcome($this->getJson('/member/_b/policy/'.$account->customer_id), 403, 'forbidden');
});

it('uses the existing Admin capability without a wildcard or customer-owner bypass', function () {
    $admin = Foundation::account('operator');
    $this->actingAs($admin);
    $request = Foundation::request(['role' => 'Admin']);
    $boundary = app(AuthorizationBoundary::class);
    expect($boundary->adminCapability($request)->allowed())->toBeTrue()
        ->and($boundary->customerOwner($request, (string) Str::uuid())->status())->toBe(404);
    DB::table('operators')->where('id', $admin->operator_id)->update(['role_reference' => 'Guide']);
    expect($boundary->adminCapability($request)->denied())->toBeTrue();
});

it('accepts only a server-allowlisted local GET destination in the correct portal', function () {
    $this->actingAs(Foundation::account());
    $principal = app(PrincipalResolver::class)->require(Foundation::request());
    $destinations = app(IntendedDestination::class);
    expect($destinations->accept('/member/_b/form', $principal, ['member.foundation.form']))->toBe('/member/_b/form');
    foreach (['https://evil.test/', '//evil.test/', '/\\evil.test/', '/%2f%2fevil.test', '/member/../admin/_b/form', '/admin/_b/form', '/member/_b/form#fragment', '/missing', '/member/_b/command', '/member/_b/form'."\r\n"] as $path) {
        expect($destinations->accept($path, $principal, ['member.foundation.form', 'admin.foundation.form']))->toBeNull();
    }
    expect($destinations->accept('/member/_b/form', $principal, []))->toBeNull();
});

it('does not trust incoming correlation IDs or leak auth query data into intended URLs', function () {
    $response = $this->withHeader('X-Request-ID', 'canary-secret')->get('/member/_b/error/auth?token=canary-secret');
    $response->assertRedirect('/login')->assertSessionHas('url.intended', '/member/_b/error/auth');
    expect(Str::isUuid($response->headers->get('X-Request-ID')))->toBeTrue();
});
