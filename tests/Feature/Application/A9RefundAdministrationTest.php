<?php

use App\Enums\AuditActorKind;
use App\Enums\ProcessingStatus;
use App\Queries\Admin\RefundRead;
use App\Services\BookingService;
use App\Services\NotificationService;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Financial\CashRecords;
use App\Support\Financial\CashSource;
use App\Support\Financial\FinancialContext;
use App\Support\Financial\ReceiptInput;
use App\Support\Financial\RefundAuthorization;
use App\Support\Financial\RefundExecution;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\EnforcedFoundationCsrf;

function a92Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a73-test', new JsonObject((object) []), app(Clock::class));
}
function a92Create($test, int $count = 2): string
{
    $identity = new BookingIdentity($test->customer, DB::table('customers')->where('id', $test->customer)->value('display_name'), null, 'Exact reviewed fixture');
    $participants = [];
    foreach (range(1, $count) as $i) {
        $participants[] = new BookingTraveler((string) Str::uuid(), $identity);
    }

    return app(BookingService::class)->create(a92Op($test), new BookingRequest((string) Str::uuid(), $test->departure, $identity, $participants))->booking_id;
}
function a92Price(string $id): array
{
    return DB::table('booking_participants')->where('booking_id', $id)->orderBy('id')->get(['id', 'tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount', 'pricing_membership_status', 'vip_discount_rate_snapshot', 'vip_discount_setting_id', 'vip_discount_amount_snapshot', 'cash_amount', 'price_snapshot_at'])->all();
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-09T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator);
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Lifecycle Guest']);
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour('Lifecycle Coast'), extra: ['capacity' => 50, 'tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
    app(SettingsService::class)->appendVipDiscountVersion(a92Op($this), '20', 'Fixture rate');
    $this->booking = a92Create($this);
    $this->participant = DB::table('booking_participants')->where('booking_id', $this->booking)->value('id');
    $this->payment = app(PaymentService::class)->recordReceipt(a92Op($this), new ReceiptInput($this->booking,
        new CashSource('bank', 'a92-receipt'), '400', CarbonImmutable::now(), 'Verified receipt', payerDescription: 'Family payer'))->id;
    app(BookingService::class)->cancelParticipant(a92Op($this), $this->participant, 'Requested cancellation');
});
afterEach(fn () => CarbonImmutable::setTestNow());

function a92Path($t): string
{
    return '/admin/bookings/'.$t->booking.'/payments/'.$t->payment.'/participants/'.$t->participant.'/refund';
}
function a92Input($t, array $changes = []): array
{
    $p = $t->get(a92Path($t))->assertOk()->viewData('page')['props'];

    return array_replace(['operation_key' => $p['operation_key'], 'amount' => '100', 'decision_reference' => 'decision-one',
        'reason' => 'Cancelled traveler approved refund', 'evidence' => 'Original receipt and cancellation verified'], $changes);
}
function a92Authorize($t, array $changes = []): string
{
    $r = $t->post(a92Path($t), a92Input($t, $changes))->assertRedirect();

    return basename($r->headers->get('Location'));
}
function a92Show($t, string $id): array
{
    return $t->get('/admin/bookings/'.$t->booking.'/refunds/'.$id)->assertOk()->viewData('page')['props'];
}
function a92Execution($t, string $id, array $changes = []): array
{
    $p = a92Show($t, $id);

    return array_replace(['operation_key' => $p['operation_key'], 'status' => 'Succeeded', 'amount' => '100',
        'bank_transaction' => 'outgoing-one', 'executed_at' => $p['now'], 'evidence' => 'Actual bank transfer verified'], $changes);
}
function a92Execute($t, string $id, array $input, string $action = 'execution')
{
    return $t->post('/admin/bookings/'.$t->booking.'/refunds/'.$id.'/'.$action, $input);
}
function a92Summary($t): array
{
    return $t->get('/admin/bookings/'.$t->booking.'/financials')->assertOk()->viewData('page')['props']['summary'];
}
it('shows bounded empty refund history and cancellation alone changes no cash facts', function () {
    $p = $this->get('/admin/bookings/'.$this->booking.'/refunds')->assertOk()->viewData('page')['props'];
    expect($p['history']['items'])->toBe([])->and($p['facts'])->toBe(['received' => '400.00', 'actual_refunded' => '0.00', 'reserved' => '0.00']);
    expect(DB::table('refunds')->count())->toBe(0);
});
it('authorizes exact cancelled source and reserves capacity without claiming money sent', function () {
    $id = a92Authorize($this);
    $r = DB::table('refunds')->where('id', $id)->sole();
    expect($r->payment_id)->toBe($this->payment)->and($r->participant_id)->toBe($this->participant)
        ->and($r->confirmed_by)->toBe($this->operator->operator_id)->and($r->confirmed_cash_refund_amount)->toBe('100.00')
        ->and($r->status)->toBe('Pending')->and($r->actual_cash_refund_amount)->toBeNull();
    expect(a92Summary($this))->toMatchArray(['cash_received' => '400.00', 'cash_refunded' => '0.00', 'net_cash_received' => '400.00', 'refund_reserved' => '100.00']);
    expect(DB::table('audit_logs')->where('action', 'refund.authorized')->count())->toBe(1);
    expect(a92Show($this, $id)['payment']['available_source'])->toBe('300.00');
});
it('records actual execution with operator audit and preserves payment and historical pricing', function () {
    $price = a92Price($this->booking);
    $payment = DB::table('payments')->sole();
    $id = a92Authorize($this);
    $input = a92Execution($this, $id);
    a92Execute($this, $id, $input)->assertRedirect();
    $p = a92Show($this, $id);
    expect($p['refund'])->toMatchArray(['authorized' => '100.00', 'actual' => '100.00', 'status' => 'Succeeded', 'reference' => 'outgoing-one']);
    expect($p['evidence']['items'][0])->toMatchArray(['operator' => 'Foundation Operator', 'outcome' => 'Succeeded', 'stored_status' => 'Succeeded']);
    expect(a92Summary($this))->toMatchArray(['gross_total' => '760.00', 'cash_received' => '400.00', 'cash_refunded' => '100.00', 'net_cash_received' => '300.00', 'refund_reserved' => '0.00']);
    expect(a92Price($this->booking))->toEqual($price)->and(DB::table('payments')->sole())->toEqual($payment);
});
it('commits discrepant execution evidence and shows NeedsReview separately from cash reconciliation', function () {
    $id = a92Authorize($this);
    a92Execute($this, $id, a92Execution($this, $id, ['amount' => '40']))->assertRedirect()->assertSessionHas('application_status', 'attention');
    $p = a92Show($this, $id);
    expect($p['result'])->toBe(['outcome' => 'NeedsReview', 'status' => 'NeedsReview']);
    expect($p['refund'])->toMatchArray(['actual' => '40.00', 'status' => 'NeedsReview', 'reference' => 'outgoing-one']);
    expect(a92Summary($this))->toMatchArray(['cash_refunded' => '40.00', 'net_cash_received' => '360.00', 'refund_reserved' => '60.00']);
    expect($p['evidence']['items'][0]['outcome'])->toBe('NeedsReview');
});
it('audits contradictory reconciliation without overwriting successful execution', function () {
    $id = a92Authorize($this);
    a92Execute($this, $id, a92Execution($this, $id))->assertRedirect();
    $before = DB::table('refunds')->where('id', $id)->sole();
    a92Execute($this, $id, a92Execution($this, $id, ['amount' => '99']), 'reconcile')->assertRedirect();
    $p = a92Show($this, $id);
    expect($p['result'])->toBe(['outcome' => 'NeedsReview', 'status' => 'Succeeded']);
    expect(DB::table('refunds')->where('id', $id)->sole())->toEqual($before);
    expect(DB::table('audit_logs')->where('action', 'refund.reconciled')->count())->toBe(1);
});
it('keeps unknown failed execution distinct from zero and permits later reconciliation', function () {
    $id = a92Authorize($this);
    a92Execute($this, $id, a92Execution($this, $id, ['status' => 'Failed', 'amount' => null, 'bank_transaction' => null, 'executed_at' => null]))->assertRedirect();
    expect(a92Show($this, $id)['refund'])->toMatchArray(['actual' => null, 'status' => 'Failed']);
    expect(a92Summary($this)['refund_reserved'])->toBe('100.00');
    a92Execute($this, $id, a92Execution($this, $id), 'reconcile')->assertRedirect();
    expect(a92Show($this, $id)['refund']['status'])->toBe('Succeeded');
});
it('replays authorization and execution after lost response without duplicate effects', function () {
    $input = a92Input($this);
    $r = $this->post(a92Path($this), $input)->assertRedirect();
    $id = basename($r->headers->get('Location'));
    $execution = a92Execution($this, $id);
    a92Execute($this, $id, $execution)->assertRedirect();
    $audit = DB::table('audit_logs')->count();
    $notifications = DB::table('notifications')->count();
    CarbonImmutable::setTestNow('2036-01-01');
    $this->post(a92Path($this), $input)->assertRedirect('/admin/bookings/'.$this->booking.'/refunds/'.$id);
    a92Execute($this, $id, $execution)->assertRedirect();
    expect(DB::table('refunds')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe($audit)->and(DB::table('notifications')->count())->toBe($notifications);
});
it('supports zero and multiple decisions while cumulative pending reservations enforce original receipt limit', function () {
    a92Authorize($this, ['amount' => '0', 'decision_reference' => 'zero']);
    a92Authorize($this, ['amount' => '250', 'decision_reference' => 'first']);
    a92Authorize($this, ['amount' => '150', 'decision_reference' => 'second']);
    $this->postJson(a92Path($this), a92Input($this, ['amount' => '0.01', 'decision_reference' => 'excess']))->assertStatus(409);
    expect(DB::table('refunds')->count())->toBe(3)->and(a92Summary($this)['refund_reserved'])->toBe('400.00');
});
it('deduplicates a decision source across fresh form operations', function () {
    $first = a92Authorize($this);
    expect(a92Authorize($this))->toBe($first);
    expect(DB::table('refunds')->count())->toBe(1);
});
it('refuses active participants and absent cancellation evidence', function () {
    $this->participant = DB::table('booking_participants')->where('booking_id', $this->booking)->where('travel_status', '<>', 'Cancelled')->value('id');
    expect($this->get(a92Path($this))->assertOk()->viewData('page')['props']['operation_key'])->toBeNull();
    $this->post(a92Path($this), ['operation_key' => (string) Str::uuid(), 'amount' => '100', 'decision_reference' => 'bad', 'reason' => 'x', 'evidence' => 'x'])->assertSessionHasErrors('operation_key');
    expect(DB::table('refunds')->count())->toBe(0);
});
it('refuses new post-start decisions but accepts actual execution of pre-start authorization', function () {
    $id = a92Authorize($this);
    CarbonImmutable::setTestNow('2036-01-01');
    $this->postJson(a92Path($this), a92Input($this, ['decision_reference' => 'late']))->assertStatus(409);
    a92Execute($this, $id, a92Execution($this, $id))->assertRedirect();
    expect(a92Show($this, $id)['refund']['status'])->toBe('Succeeded');
});
it('refuses execution time outside authorization and current time', function () {
    $id = a92Authorize($this);
    foreach (['2026-10-08T00:00:00+00:00', '2036-01-01T00:00:00+00:00'] as $at) {
        $input = a92Execution($this, $id, ['executed_at' => $at]);
        $this->postJson('/admin/bookings/'.$this->booking.'/refunds/'.$id.'/execution', $input)->assertStatus(409);
    }
    expect(DB::table('refunds')->value('actual_cash_refund_amount'))->toBeNull();
});
it('rejects client authority and scope substitution for sources refunds and operation keys', function () {
    $input = a92Input($this);
    $other = a92Create($this, 1);
    $this->get(str_replace($this->booking, $other, a92Path($this)))->assertNotFound();
    foreach (['confirmed_by', 'cancellation_audit_id', 'source_key', 'booking_id', 'confirmed_cash_refund_amount'] as $field) {
        $this->post(a92Path($this), $input + [$field => (string) Str::uuid()])->assertSessionHasErrors('_form');
    }
    $id = a92Authorize($this);
    $execution = a92Execution($this, $id);
    $this->get('/admin/bookings/'.$other.'/refunds/'.$id)->assertNotFound();
    $this->post('/admin/bookings/'.$other.'/refunds/'.$id.'/execution', $execution)->assertNotFound();
    $second = a92Authorize($this, ['decision_reference' => 'second']);
    a92Execute($this, $second, $execution)->assertSessionHasErrors('operation_key');
    a92Execute($this, $id, $execution + ['authorized' => '1'])->assertSessionHasErrors('_form');
});
it('refuses Customer access to refund reads and mutations', function () {
    $id = a92Authorize($this);
    $input = a92Execution($this, $id);
    $this->actingAs(ApplicationFoundation::account());
    $this->get('/admin/bookings/'.$this->booking.'/refunds')->assertForbidden();
    a92Execute($this, $id, $input)->assertForbidden();
    $this->post(a92Path($this), [])->assertForbidden();
});
it('bounds refund and audit history query counts without leaking raw evidence', function () {
    for ($i = 0; $i < 21; $i++) {
        a92Authorize($this, ['amount' => '1', 'decision_reference' => 'bounded-'.$i]);
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    $read = app(RefundRead::class);
    $p = $read->page($this->booking, 1);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($p['items'])->toHaveCount(20)->and($p['pagination']['total'])->toBe(21)->and($queries)->toBe(3);
    expect($read->page($this->booking, 2)['items'])->toHaveCount(1);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $d = $read->detail($this->booking, $p['items'][0]['id'], 1);
    $detail = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($detail)->toBeLessThanOrEqual(5)->and(json_encode($d))->not->toContain('source_key', 'operation_key', 'after_values');
});
it('enforces CSRF without financial writes', function () {
    $input = a92Input($this);
    $this->app->instance(PreventRequestForgery::class, new EnforcedFoundationCsrf($this->app, $this->app['encrypter']));
    $this->post(a92Path($this), $input)->assertStatus(419);
    expect(DB::table('refunds')->count())->toBe(0);
});
it('exposes only approved refund mutations and no financial correction or cash movement', function () {
    $routes = collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with($r->getName() ?? '', 'admin.refunds.') && in_array('POST', $r->methods()));
    expect($routes->map(fn ($r) => $r->getName())->values()->all())->toBe(['admin.refunds.authorize', 'admin.refunds.execution', 'admin.refunds.reconcile']);
    expect(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('referral_reward_events')->count())->toBe(0);
});
it('keeps Customer refund reads safe without exposing execution or Admin evidence', function () {
    $account = ApplicationFoundation::account();
    $this->customer = $account->customer_id;
    $this->booking = a92Create($this, 1);
    $this->participant = DB::table('booking_participants')->where('booking_id', $this->booking)->value('id');
    $this->payment = app(PaymentService::class)->recordReceipt(a92Op($this), new ReceiptInput($this->booking, new CashSource('bank', 'member'), '200', CarbonImmutable::now(), 'Private receipt evidence', payerDescription: 'Private payer'))->id;
    app(BookingService::class)->cancelParticipant(a92Op($this), $this->participant, 'Private cancellation');
    $id = a92Authorize($this);
    a92Execute($this, $id, a92Execution($this, $id))->assertRedirect();
    $this->actingAs($account);
    $trip = $this->get('/member/trips/'.$this->booking)->assertOk()->viewData('page')['props']['trip'];
    expect($trip['payments'])->toBe(['currency' => 'NZD', 'received' => '200.00', 'actual_refunded' => '100.00']);
    expect(json_encode($trip))->not->toContain('outgoing-one', 'Actual bank transfer verified', 'Foundation Operator', 'source_key', 'Private payer');
});
it('serializes competing authorizations and rechecks pending capacity after commit', function () {
    config(['database.connections.a92_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('a92_competitor');
    $other->statement("SET lock_timeout='100ms'");
    $evidence = new ServiceEvidence($other, new AuditWriter);
    $rival = new RefundService($evidence, new ServiceAccess, new FinancialContext(new PostgresLocks), new CashRecords($evidence, new AuditWriter, new NotificationService));
    $audit = DB::table('audit_logs')->where('action', 'participant.cancelled')->value('id');
    $command = new RefundAuthorization($this->payment, $this->participant, new CashSource('decision', 'winner'), '300', $audit, 'Approved', 'Source checked');
    $second = new RefundAuthorization($this->payment, $this->participant, new CashSource('decision', 'loser'), '300', $audit, 'Approved', 'Source checked');
    $op = a92Op($this);
    $blocked = false;
    DB::listen(function ($q) use ($rival, $second, $op, &$blocked) {
        if (! $blocked && $q->connectionName === 'pgsql_runtime' && str_starts_with($q->sql, 'insert into "refunds"')) {
            $blocked = true;
            try {
                $rival->authorizeRefund($op, $second);
                test()->fail('Refund lock bypassed');
            } catch (QueryException $e) {
                expect($e->errorInfo[0])->toBe('55P03');
            }
        }
    });
    app(RefundService::class)->authorizeRefund(a92Op($this), $command);
    expect(fn () => $rival->authorizeRefund($op, $second))->toThrow(ApplicationError::class, 'refund_exceeds_receipt');
    expect($blocked)->toBeTrue()->and(DB::table('refunds')->count())->toBe(1)->and(a92Summary($this)['refund_reserved'])->toBe('300.00');
});
it('serializes execution and receipt races and preserves one immutable execution fact', function () {
    $id = a92Authorize($this);
    config(['database.connections.a92_execution' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('a92_execution');
    $other->statement("SET lock_timeout='100ms'");
    $evidence = new ServiceEvidence($other, new AuditWriter);
    $records = new CashRecords($evidence, new AuditWriter, new NotificationService);
    $rival = new RefundService($evidence, new ServiceAccess, new FinancialContext(new PostgresLocks), $records);
    $payer = new PaymentService($evidence, new ServiceAccess, new FinancialContext(new PostgresLocks), $records);
    $execution = new RefundExecution(ProcessingStatus::Succeeded, 'Verified', '100', new CashSource('bank-out', 'race'), CarbonImmutable::now());
    $receipt = new ReceiptInput($this->booking, new CashSource('bank-in', 'race'), '50', CarbonImmutable::now(), 'Verified', payerDescription: 'Payer');
    $op = a92Op($this);
    $blocked = false;
    DB::listen(function ($q) use ($rival, $payer, $execution, $receipt, $id, $op, &$blocked) {
        if (! $blocked && $q->connectionName === 'pgsql_runtime' && str_starts_with($q->sql, 'update "refunds"')) {
            $blocked = true;
            foreach ([fn () => $rival->recordExecution($op, $id, $execution), fn () => $payer->recordReceipt($op, $receipt)] as $run) {
                try {
                    $run();
                    test()->fail('Financial lock bypassed');
                } catch (QueryException $e) {
                    expect($e->errorInfo[0])->toBe('55P03');
                }
            }
        }
    });
    $first = app(RefundService::class)->recordExecution(a92Op($this), $id, $execution);
    $second = $rival->recordExecution($op, $id, $execution);
    $payer->recordReceipt(a92Op($this), $receipt);
    expect($blocked)->toBeTrue()->and($second->id)->toBe($first->id)->and(DB::table('audit_logs')->where('action', 'refund.result-change')->count())->toBe(1);
    expect(a92Summary($this))->toMatchArray(['cash_received' => '450.00', 'cash_refunded' => '100.00', 'refund_reserved' => '0.00']);
});
it('requires Admin capability even for an authenticated Operator', function () {
    $input = a92Input($this);
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Reader']);
    $this->get('/admin/bookings/'.$this->booking.'/refunds')->assertForbidden();
    $this->post(a92Path($this), $input)->assertForbidden();
});
it('refuses absent cancellation evidence at the service boundary even with a valid form key', function () {
    $input = a92Input($this);
    $this->withSession(['refund_authorizations' => [$input['operation_key'] => (string) Str::uuid()]]);
    session()->save();
    $this->postJson(a92Path($this), $input)->assertStatus(409);
    expect(DB::table('refunds')->count())->toBe(0);
});
it('does not reuse one bank execution occurrence for another refund decision', function () {
    $id = a92Authorize($this);
    a92Execute($this, $id, a92Execution($this, $id))->assertRedirect();
    $other = a92Authorize($this, ['decision_reference' => 'other']);
    $input = a92Execution($this, $other);
    $this->postJson('/admin/bookings/'.$this->booking.'/refunds/'.$other.'/execution', $input)->assertStatus(409);
    expect(DB::table('refunds')->where('id', $other)->value('actual_cash_refund_amount'))->toBeNull();
});
it('keeps application mutation query costs bounded including locks audits and notifications', function () {
    $input = a92Input($this);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $r = $this->post(a92Path($this), $input)->assertRedirect();
    $authorize = count(DB::getQueryLog());
    DB::disableQueryLog();
    $id = basename($r->headers->get('Location'));
    $execution = a92Execution($this, $id);
    DB::flushQueryLog();
    DB::enableQueryLog();
    a92Execute($this, $id, $execution)->assertRedirect();
    $execute = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($authorize)->toBeLessThanOrEqual(85)->and($execute)->toBeLessThanOrEqual(85);
    file_put_contents('/tmp/a92-query-counts.json', json_encode(['authorize' => $authorize, 'execution' => $execute]));
});
