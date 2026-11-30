<?php

use App\Enums\AuditActorKind;
use App\Http\Middleware\RequirePortal;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\ServiceAccess;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ApplicationFoundation as Foundation;
use Tests\Support\EnforcedFoundationCsrf;

uses()->group('a0-phase-a');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test' || ! app()->environment('testing')) {
        throw new RuntimeException('Foundation tests require isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    app(Kernel::class);
    Route::middleware('web')->group(function () {
        Route::get('/member/_intent', function (Request $request) {
            return response()->json(['operation_key' => app(OperationKeys::class)->issue($request, 'foundation.submit')]);
        })->middleware('portal:member');
        Route::post('/member/_intent', function (Request $request) {
            $context = app(HttpOperationContext::class)->make($request, 'foundation.submit', null, 'a0-v1', new JsonObject((object) []));

            return response()->json(['operation' => $context->operationKey, 'account' => $context->actor->initiatingAccountId]);
        })->middleware('portal:member');
        foreach (['member', 'admin'] as $portal) {
            Route::prefix($portal)->name($portal.'.')->middleware('portal:'.$portal)->group(function () {
                Route::get('/_foundation', fn () => response()->noContent())->name('foundation.test');
                Route::post('/_foundation', fn () => response()->noContent());
            });
        }
    });
});

it('resolves an anonymous request to no principal and cannot create a system actor', function () {
    $request = Foundation::request(['actor_id' => 'System']);
    expect(app(PrincipalResolver::class)->resolve($request))->toBeNull();
    expect(fn () => app(HttpOperationContext::class)->actor($request))->toThrow(AuthenticationException::class);
});

it('resolves minimal persisted ownership even when the guard model is stale', function (string $type) {
    $account = Foundation::account($type);
    $this->actingAs($account, 'web');
    $expected = $account->{$type.'_id'};
    $account->{$type.'_id'} = (string) Str::uuid();
    $principal = app(PrincipalResolver::class)->require(Foundation::request());
    expect($principal->accountId)->toBe($account->id)
        ->and($principal->ownerId)->toBe($expected)
        ->and($principal->type)->toBe(PrincipalType::from($type))
        ->and(array_keys(get_object_vars($principal)))->toBe(['accountId', 'type', 'ownerId', 'operatorEmailVerified']);
})->with(['customer', 'operator']);

it('invalidates a disabled account and its form intents instead of trusting the cached session user', function () {
    $account = Foundation::account();
    $this->actingAs($account);
    $request = Foundation::request();
    $key = app(OperationKeys::class)->issue($request, 'foundation.command');
    DB::table('auth_accounts')->where('id', $account->id)->update(['disabled_at' => now()]);
    expect(fn () => app(PrincipalResolver::class)->resolve($request))->toThrow(AuthenticationException::class);
    expect(Auth::guard('web')->check())->toBeFalse()
        ->and($request->session()->get('application.operation_intents.'.$key))->toBeNull();
});

it('refuses an unsupported guard principal', function () {
    $this->actingAs(new GenericUser(['id' => (string) Str::uuid()]));
    expect(fn () => app(PrincipalResolver::class)->resolve(Foundation::request()))->toThrow(AuthenticationException::class);
});

it('redirects anonymous browser requests only to their own reserved login', function (string $portal, string $login) {
    $this->get('/'.$portal.'/_foundation')->assertRedirect($login);
    $this->getJson('/'.$portal.'/_foundation')->assertUnauthorized();
})->with([['member', '/login'], ['admin', '/admin/login']]);

it('allows only the matching portal with no cross portal redirect', function (string $type, string $own, string $other) {
    $this->actingAs(Foundation::account($type), 'web');
    $this->get('/'.$own.'/_foundation')->assertNoContent();
    $this->get('/'.$other.'/_foundation')->assertForbidden()->assertHeaderMissing('Location');
    expect(Auth::guard('web')->user()->{$type.'_id'})->not->toBeNull();
})->with([['customer', 'member', 'admin'], ['operator', 'admin', 'member']]);

it('does not require Customer email Active or VIP status to enter the member portal', function () {
    $account = Foundation::account();
    expect($account->email)->toBeNull()->and($account->email_verified_at)->toBeNull();
    $this->actingAs($account)->get('/member/_foundation')->assertNoContent();
});

it('refuses unverified Operator access without adding a verification workflow', function () {
    $this->actingAs(Foundation::account('operator', ['email_verified_at' => null]));
    $this->get('/admin/_foundation')->assertForbidden();
    // A1 now provides login; an unverified existing Operator still cannot enter.
    $this->get('/admin/login')->assertForbidden();
});

it('does not turn portal association into an Admin action capability', function () {
    $account = Foundation::account('operator');
    DB::table('operators')->where('id', $account->operator_id)->update(['role_reference' => 'Guide']);
    $this->actingAs($account)->get('/admin/_foundation')->assertNoContent();
    $actor = app(HttpOperationContext::class)->actor(Foundation::request());
    expect(fn () => app(ServiceAccess::class)->admin(DB::connection(), $actor))
        ->toThrow(ApplicationError::class, 'forbidden');
});

it('constructs only the authenticated S0 actor despite every spoof field', function (string $type) {
    $account = Foundation::account($type);
    $this->actingAs($account);
    $request = Foundation::request(array_fill_keys(['actor_id', 'customer_id', 'operator_id', 'owner_id', 'role', 'portal_type'], 'System'));
    $actor = app(HttpOperationContext::class)->actor($request);
    expect($actor->initiatingAccountId)->toBe($account->id)
        ->and($actor->kind)->toBe($type === 'customer' ? AuditActorKind::System : AuditActorKind::Operator)
        ->and($actor->initiatingCustomerId)->toBe($type === 'customer' ? $account->customer_id : null)
        ->and($actor->operatorId)->toBe($type === 'operator' ? $account->operator_id : null);
})->with(['customer', 'operator']);

it('issues opaque distinct intents and preserves stable retry context without consuming them', function () {
    $this->actingAs(Foundation::account());
    $request = Foundation::request();
    $keys = app(OperationKeys::class);
    $key = $keys->issue($request, 'foundation.command', 'target');
    expect(Str::isUuid($key))->toBeTrue()->and($keys->issue($request, 'foundation.command', 'target'))->not->toBe($key);
    $request->merge(['operation_key' => $key]);
    $factory = app(HttpOperationContext::class);
    $first = $factory->make($request, 'foundation.command', 'target', 'a0-v1', new JsonObject((object) ['safe' => 'value']));
    $second = $factory->make($request, 'foundation.command', 'target', 'a0-v1', new JsonObject((object) ['safe' => 'value']));
    expect($first)->toBeInstanceOf(OperationContext::class)->and($first->operationKey)->toBe($second->operationKey)
        ->toStartWith('http:')->and($first->actor->initiatingAccountId)->not->toBeNull()
        ->and($first->ruleVersion)->toBe('a0-v1');
    // Changed commands keep their identity: S0 comparison, not transport, rejects durable conflicts.
    $changed = $factory->make($request, 'foundation.command', 'target', 'a0-v1', new JsonObject((object) ['safe' => 'changed']));
    expect($changed->operationKey)->toBe($first->operationKey);
    expect(fn () => $first->command->assertSame($changed->command))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('refuses missing malformed tampered and invented keys', function (mixed $key) {
    $this->actingAs(Foundation::account());
    expect(fn () => app(OperationKeys::class)->validate(Foundation::request(['operation_key' => $key]), 'foundation.command'))
        ->toThrow(ValidationException::class);
})->with([null, '', 'tampered', ['injection'], '11111111-1111-4111-8111-111111111111']);

it('refuses cross action and cross target reuse', function (string $action, ?string $target) {
    $this->actingAs(Foundation::account());
    $request = Foundation::request();
    $keys = app(OperationKeys::class);
    $request->merge(['operation_key' => $keys->issue($request, 'foundation.command', 'target')]);
    expect(fn () => $keys->validate($request, $action, $target))->toThrow(ValidationException::class);
})->with([['foundation.other', 'target'], ['foundation.command', 'other'], ['foundation.command', null]]);

it('refuses cross account reuse even inside the same session', function () {
    $this->actingAs(Foundation::account());
    $request = Foundation::request();
    $keys = app(OperationKeys::class);
    $request->merge(['operation_key' => $keys->issue($request, 'foundation.command')]);
    $this->actingAs(Foundation::account());
    expect(fn () => $keys->validate($request, 'foundation.command'))->toThrow(ValidationException::class);
});

it('refuses copied intent state in a different session', function () {
    $this->actingAs(Foundation::account());
    $request = Foundation::request();
    $keys = app(OperationKeys::class);
    $request->merge(['operation_key' => $keys->issue($request, 'foundation.command')]);
    $request->session()->migrate();
    expect(fn () => $keys->validate($request, 'foundation.command'))->toThrow(ValidationException::class);
});

it('loads the principal through the real session guard without actingAs', function () {
    $account = Foundation::account();
    $guardName = Auth::guard('web')->getName();
    Auth::forgetGuards();
    $this->withSession([$guardName => $account->id])->get('/member/_foundation')->assertNoContent();
});

it('keeps portal mutations under real CSRF protection', function () {
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->actingAs(Foundation::account());
    $this->post('/member/_foundation')->assertStatus(419);
    $this->withSession(['_token' => 'foundation-csrf'])->post('/member/_foundation', ['_token' => 'foundation-csrf'])->assertNoContent();
});

it('preserves portal aliases and grouping as approved authentication routes are added', function () {
    Route::getRoutes()->refreshNameLookups();
    expect(app('router')->getMiddleware()['portal'])->toBe(RequirePortal::class);
    expect(Route::getRoutes()->getByName('member.foundation.test')->gatherMiddleware())->toContain('web', 'portal:member');
    foreach (['member', 'admin'] as $portal) {
        $route = Route::getRoutes()->getByName($portal.'.home');
        expect($route)->not->toBeNull();
        expect($route->uri())->toBe($portal);
        expect($route->gatherMiddleware())->toContain('web', 'portal:'.$portal, 'auth.session');
    }
    expect(file_get_contents(base_path('routes/web.php')))->toContain("name('public.')");
    expect(file_get_contents(base_path('routes/auth.php')))->toContain("name('auth.customer.')", "name('auth.operator.')");
    // A2 supplies Member login; A3 registration exists but delivery is disabled by default.
    $this->get('/login')->assertOk();
    config(['registration.enabled' => false]);
    $this->postJson('/register')->assertServiceUnavailable();
    $this->get('/forgot-password')->assertNotFound();
    $this->get('/up')->assertOk();
});

it('transports a form intent through HTTP and replays only with the originating session', function () {
    $account = Foundation::account();
    $this->actingAs($account);
    $issued = $this->get('/member/_intent')->assertOk();
    $this->withCredentials()->withCookie(config('session.cookie'), $issued->getCookie(config('session.cookie'))->getValue());
    $payload = ['operation_key' => $issued->json('operation_key'), 'actor_id' => 'System'];
    $first = $this->postJson('/member/_intent', $payload)->assertOk()->assertJsonPath('account', $account->id);
    $this->postJson('/member/_intent', $payload)->assertOk()->assertJsonPath('operation', $first->json('operation'));
    $this->postJson('/member/_intent', [])->assertUnprocessable()->assertJsonValidationErrors('operation_key');
});
