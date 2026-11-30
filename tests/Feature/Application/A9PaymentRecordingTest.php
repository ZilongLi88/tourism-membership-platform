<?php

use App\Enums\AuditActorKind;
use App\Enums\ProcessingStatus;
use App\Queries\Admin\BookingFinancialRead;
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
use Tests\Support\MemberPortalFoundation;

function a91Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a73-test', new JsonObject((object) []), app(Clock::class));
}
function a91Create($test, int $count = 2): string
{
    $identity = new BookingIdentity($test->customer, DB::table('customers')->where('id', $test->customer)->value('display_name'), null, 'Exact reviewed fixture');
    $participants = [];
    foreach (range(1, $count) as $i) {
        $participants[] = new BookingTraveler((string) Str::uuid(), $identity);
    }

    return app(BookingService::class)->create(a91Op($test), new BookingRequest((string) Str::uuid(), $test->departure, $identity, $participants))->booking_id;
}
function a91Price(string $id): array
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
    app(SettingsService::class)->appendVipDiscountVersion(a91Op($this), '20', 'Fixture rate');
    $this->booking = a91Create($this);
});
afterEach(fn () => CarbonImmutable::setTestNow());

function a91View($test, ?string $booking = null): array
{
    return $test->get('/admin/bookings/'.($booking ?? $test->booking).'/financials')->assertOk()->viewData('page')['props'];
}
function a91Input($test, array $changes = []): array
{
    return array_replace(['operation_key' => a91View($test)['operation_key'], 'amount' => '400.00',
        'payer' => 'Family payer, not traveler', 'bank_transaction' => 'verified-bank-001',
        'bank_reference' => 'Family holiday', 'evidence' => 'Checked bank statement against actual receipt',
        'received_at' => '2026-10-08T12:30:00+13:00'], $changes);
}
function a91Post($test, array $input, ?string $booking = null)
{
    return $test->post('/admin/bookings/'.($booking ?? $test->booking).'/payments', $input);
}

it('projects zero receipt summary from frozen participant prices without financial internals', function () {
    $d = a91View($this);
    expect($d['summary'])->toMatchArray(['gross_total' => '760.00', 'cash_received' => '0.00', 'net_cash_received' => '0.00', 'outstanding' => '760.00', 'overpaid' => '0.00', 'state' => 'Unpaid', 'receipt_count' => 0]);
    expect($d['history']['items'])->toBe([])->and($d['booking']['reference'])->toStartWith('RT-');
    expect(json_encode([$d['summary'], $d['history']]))->not->toContain('source_key', 'operation_key', 'audit_logs', 'password');
});
it('records verified transfer with exact payer amount effective time operator source and audit evidence', function () {
    $input = a91Input($this);
    DB::flushQueryLog();
    DB::enableQueryLog();
    a91Post($this, $input)->assertRedirect('/admin/bookings/'.$this->booking.'/financials');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($queries)->toBeLessThanOrEqual(70);
    file_put_contents('/tmp/a91-mutation-queries.txt', (string) $queries);
    $p = DB::table('payments')->sole();
    expect($p->amount_received)->toBe('400.00')->and($p->payer_description)->toBe($input['payer'])->and($p->payer_customer_id)->toBeNull()
        ->and($p->method)->toBe('bank_transfer')->and($p->currency)->toBe('NZD')->and($p->confirmed_by)->toBe($this->operator->operator_id)
        ->and(CarbonImmutable::parse($p->received_at)->utc()->toIso8601String())->toBe('2026-10-07T23:30:00+00:00');
    expect(DB::table('audit_logs')->where('action', 'payment.recorded')->count())->toBe(1);
    $audit = json_decode(DB::table('audit_logs')->where('action', 'payment.source')->value('after_values'), true);
    expect(json_decode($audit['intent']['evidence'], true))->toBe(['verification' => $input['evidence'], 'bank_reference' => $input['bank_reference']]);
    $d = a91View($this);
    expect($d['summary']['state'])->toBe('Recorded')->and($d['summary']['outstanding'])->toBe('360.00')
        ->and($d['history']['items'][0]['reference'])->toBe('verified-bank-001')->and($d['history']['items'][0]['operator'])->toBe('Foundation Operator');
});
it('supports multiple actual receipts and factual overpayment with reused casual bank reference', function () {
    a91Post($this, a91Input($this))->assertRedirect();
    a91Post($this, a91Input($this, ['amount' => '360', 'bank_transaction' => 'verified-bank-002']))->assertRedirect();
    expect(a91View($this)['summary'])->toMatchArray(['cash_received' => '760.00', 'outstanding' => '0.00', 'overpaid' => '0.00', 'state' => 'Recorded']);
    a91Post($this, a91Input($this, ['amount' => '10', 'bank_transaction' => 'verified-bank-003']))->assertRedirect();
    expect(a91View($this)['summary'])->toMatchArray(['cash_received' => '770.00', 'outstanding' => '0.00', 'overpaid' => '10.00', 'receipt_count' => 3]);
});
it('replays a lost response without duplicate receipt audit or notification and rejects altered intent', function () {
    $input = a91Input($this);
    a91Post($this, $input)->assertRedirect();
    $audits = DB::table('audit_logs')->count();
    $notifications = DB::table('notifications')->count();
    a91Post($this, $input)->assertRedirect();
    expect(DB::table('payments')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe($audits)->and(DB::table('notifications')->count())->toBe($notifications);
    $this->postJson('/admin/bookings/'.$this->booking.'/payments', array_replace($input, ['amount' => '401']))->assertStatus(409);
});
it('deduplicates one verified bank occurrence even with a new form operation', function () {
    a91Post($this, a91Input($this))->assertRedirect();
    $notifications = DB::table('notifications')->count();
    a91Post($this, a91Input($this))->assertRedirect();
    expect(DB::table('payments')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe($notifications);
});
it('rejects invalid money without financial effects', function (string $amount) {
    a91Post($this, a91Input($this, ['amount' => $amount]))->assertSessionHasErrors('amount');
    expect(DB::table('payments')->count())->toBe(0);
})->with(['0', '-1', '1.001', '1e3', '1000000000000', 'NaN']);
it('refuses future receipt and ambiguous timestamp safely', function () {
    $input = a91Input($this, ['received_at' => '2036-01-01T12:00:00+13:00']);
    $this->postJson('/admin/bookings/'.$this->booking.'/payments', $input)->assertStatus(422);
    a91Post($this, array_replace($input, ['received_at' => '2026-10-08 12:00']))->assertSessionHasErrors('received_at');
    expect(DB::table('payments')->count())->toBe(0);
});
it('refuses cross booking keys and client financial or operator authority', function () {
    $other = a91Create($this, 1);
    $input = a91Input($this);
    a91Post($this, $input, $other)->assertSessionHasErrors('operation_key');
    foreach (['booking_id', 'confirmed_by', 'gross_total', 'payment_status', 'payer_customer_id', 'method', 'source_key'] as $field) {
        a91Post($this, $input + [$field => (string) Str::uuid()])->assertSessionHasErrors('_form');
    }
    expect(DB::table('payments')->count())->toBe(0);
});
it('denies Customer and wrong capability access', function () {
    $input = a91Input($this);
    $this->actingAs(ApplicationFoundation::account());
    $this->getJson('/admin/bookings/'.$this->booking.'/financials')->assertForbidden();
    $this->postJson('/admin/bookings/'.$this->booking.'/payments', $input)->assertForbidden();
    $this->actingAs($this->operator);
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Reader']);
    $this->getJson('/admin/bookings/'.$this->booking.'/financials')->assertForbidden();
    $this->postJson('/admin/bookings/'.$this->booking.'/payments', $input)->assertForbidden();
});
it('preserves CSRF on receipt recording', function () {
    $input = a91Input($this);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    a91Post($this, $input)->assertStatus(419);
    expect(DB::table('payments')->count())->toBe(0);
});
it('preserves historical price and cash facts after cancellation and catalog changes', function () {
    $before = a91Price($this->booking);
    a91Post($this, a91Input($this))->assertRedirect();
    app(BookingService::class)->cancelBooking(a91Op($this), $this->booking, 'Customer cancellation');
    DB::table('departures')->where('id', $this->departure)->update(['tour_fee_amount' => '900']);
    CarbonImmutable::setTestNow('2026-10-09T00:00:01Z');
    app(SettingsService::class)->appendVipDiscountVersion(a91Op($this), '30', 'Later discount');
    a91Post($this, a91Input($this, ['amount' => '360', 'bank_transaction' => 'after-cancellation']))->assertRedirect();
    $d = a91View($this);
    expect($d['booking']['status'])->toBe('Cancelled')->and($d['summary']['gross_total'])->toBe('760.00')->and($d['summary']['cash_received'])->toBe('760.00')
        ->and(a91Price($this->booking))->toEqual($before)->and(DB::table('refunds')->count())->toBe(0);
});
it('bounds payment history and avoids per receipt operator queries', function () {
    foreach (range(1, 21) as $i) {
        MemberPortalFoundation::payment($this->booking, $this->customer);
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    $d = app(BookingFinancialRead::class)->detail($this->booking, a91Op($this)->actor);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($d['history']['items'])->toHaveCount(20)->and($d['history']['pagination']['total'])->toBe(21)->and($count)->toBeLessThanOrEqual(7);
    expect(app(BookingFinancialRead::class)->detail($this->booking, a91Op($this)->actor, 2)['history']['items'])->toHaveCount(1);
    file_put_contents('/tmp/a91-query-count.txt', (string) $count);
});
it('includes actual refund evidence and separates unexecuted reservation without repricing', function () {
    a91Post($this, a91Input($this))->assertRedirect();
    $p = DB::table('payments')->sole();
    $participant = DB::table('booking_participants')->where('booking_id', $this->booking)->value('id');
    app(BookingService::class)->cancelParticipant(a91Op($this), $participant, 'Refund fixture cancellation');
    $audit = DB::table('audit_logs')->where('action', 'participant.cancelled')->value('id');
    $refunds = app(RefundService::class);
    $r = $refunds->authorizeRefund(a91Op($this), new RefundAuthorization($p->id, $participant,
        new CashSource('decision', 'fixture'), '100', $audit, 'Historical decision', 'Verified source'));
    $refunds->recordExecution(a91Op($this), $r->id, new RefundExecution(ProcessingStatus::NeedsReview,
        'Observed partial bank result requiring review', '40', new CashSource('outgoing', 'fixture'), CarbonImmutable::now()));
    expect(a91View($this)['summary'])->toMatchArray(['gross_total' => '760.00', 'cash_received' => '400.00',
        'cash_refunded' => '40.00', 'net_cash_received' => '360.00', 'outstanding' => '400.00', 'refund_reserved' => '60.00']);
});
it('updates existing scoped Customer facts without exposing Admin evidence or payment controls', function () {
    $account = ApplicationFoundation::account();
    $this->customer = $account->customer_id;
    $this->booking = a91Create($this, 1);
    a91Post($this, a91Input($this))->assertRedirect();
    $this->actingAs($account);
    $props = $this->get('/member/trips/'.$this->booking)->assertOk()->viewData('page')['props']['trip'];
    expect($props['payments'])->toBe(['currency' => 'NZD', 'received' => '400.00', 'actual_refunded' => '0.00']);
    expect(json_encode($props))->not->toContain('verified-bank-001', 'Family payer', 'Checked bank statement', 'Foundation Operator', 'source_key');
});
it('serializes competing receipt operations and deduplicates the same external source after commit', function () {
    config(['database.connections.a91_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('a91_competitor');
    $other->statement("SET lock_timeout='100ms'");
    $evidence = new ServiceEvidence($other, new AuditWriter);
    $rival = new PaymentService($evidence, new ServiceAccess,
        new FinancialContext(new PostgresLocks),
        new CashRecords($evidence, new AuditWriter, new NotificationService));
    $command = new ReceiptInput($this->booking, new CashSource('bank', 'concurrent'),
        '500', CarbonImmutable::now()->subDay(), 'Verified transfer', payerDescription: 'Payer');
    $otherOperator = ApplicationFoundation::account('operator');
    $op = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $otherOperator->operator_id), 'a91-test', new JsonObject((object) []), app(Clock::class));
    $contended = false;
    DB::listen(function ($query) use ($rival, $command, $op, &$contended) {
        if (! $contended && $query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "payments"')) {
            $contended = true;
            try {
                $rival->recordReceipt($op, $command);
                test()->fail('Competing receipt bypassed financial locks');
            } catch (QueryException $error) {
                expect($error->errorInfo[0])->toBe('55P03');
            }
        }
    });
    $first = app(PaymentService::class)->recordReceipt(a91Op($this), $command);
    $second = $rival->recordReceipt($op, $command);
    expect($contended)->toBeTrue()->and($second->id)->toBe($first->id)->and(DB::table('payments')->count())->toBe(1)
        ->and($other->transactionLevel())->toBe(0)->and(a91View($this)['summary']['cash_received'])->toBe('500.00');
    $rival->recordReceipt(a91Op($this), new ReceiptInput($this->booking, new CashSource('bank', 'second-actual-transfer'),
        '500', CarbonImmutable::now()->subDay(), 'Second verified transfer', payerDescription: 'Payer'));
    expect(a91View($this)['summary'])->toMatchArray(['cash_received' => '1000.00', 'overpaid' => '240.00', 'receipt_count' => 2]);
});
it('rejects reassignment of a verified receipt to a different Booking', function () {
    a91Post($this, a91Input($this))->assertRedirect();
    $other = a91Create($this, 1);
    $input = a91Input($this, ['operation_key' => a91View($this, $other)['operation_key']]);
    $this->postJson('/admin/bookings/'.$other.'/payments', $input)->assertStatus(409);
    expect(DB::table('payments')->count())->toBe(1)->and(a91View($this, $other)['summary']['cash_received'])->toBe('0.00');
});
it('keeps payment creation separate from A9-2 refunds and exposes no payment correction or Customer mutation', function () {
    $routes = collect(app('router')->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'payments') || str_contains($r->uri(), 'financials'));
    $mutations = $routes->reject(fn ($r) => str_starts_with($r->getName() ?? '', 'admin.refunds.'))->filter(fn ($r) => array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']))->map(fn ($r) => $r->uri())->values()->all();
    expect($mutations)->toBe(['admin/bookings/{booking}/payments']);
    expect(DB::table('refunds')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('referral_reward_events')->count())->toBe(0);
});
it('shows the successful receipt even when its effective date is outside the first history page', function () {
    foreach (range(1, 21) as $i) {
        MemberPortalFoundation::payment($this->booking, $this->customer);
    }
    a91Post($this, a91Input($this))->assertSessionHas('recorded_receipt.receipt.amount', '400.00');
    $view = a91View($this);
    expect($view['recorded_receipt'])->toMatchArray(['amount' => '400.00', 'payer' => 'Family payer, not traveler', 'reference' => 'verified-bank-001'])
        ->and($view['history']['items'])->toHaveCount(20)->and($view['summary']['receipt_count'])->toBe(22);
    expect(collect($view['history']['items'])->pluck('reference')->all())->not->toContain('verified-bank-001');
    expect(a91View($this)['recorded_receipt'])->toBeNull();
});
it('rejects a form key not owned by the current session', function () {
    $input = a91Input($this);
    $this->withSession(['application.operation_intents.'.$input['operation_key'].'.session' => 'foreign-session']);
    session()->save();
    a91Post($this, $input)->assertSessionHasErrors('operation_key');
    expect(DB::table('payments')->count())->toBe(0);
});
