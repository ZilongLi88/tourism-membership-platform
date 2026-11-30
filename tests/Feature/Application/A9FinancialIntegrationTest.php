<?php

use App\Enums\AuditActorKind;
use App\Queries\Admin\BookingFinancialRead;
use App\Queries\Admin\RefundRead;
use App\Queries\CustomerBookingReceipt;
use App\Queries\Member\InboxRead;
use App\Queries\Member\TripsRead;
use App\Services\BookingService;
use App\Services\NotificationService;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Services\TourService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Financial\CashRecords;
use App\Support\Financial\CashSource;
use App\Support\Financial\FinancialContext;
use App\Support\Financial\ReceiptInput;
use App\Support\Financial\RefundAuthorization;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;

function a93Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a73-test', new JsonObject((object) []), app(Clock::class));
}
function a93Create($test, int $count = 2): string
{
    $identity = new BookingIdentity($test->customer, DB::table('customers')->where('id', $test->customer)->value('display_name'), null, 'Exact reviewed fixture');
    $participants = [];
    foreach (range(1, $count) as $i) {
        $participants[] = new BookingTraveler((string) Str::uuid(), $identity);
    }

    return app(BookingService::class)->create(a93Op($test), new BookingRequest((string) Str::uuid(), $test->departure, $identity, $participants))->booking_id;
}
function a93Price(string $id): array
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
    $this->member = ApplicationFoundation::account();
    $this->customer = $this->member->customer_id;
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour('Lifecycle Coast'), extra: ['capacity' => 50, 'tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
    app(SettingsService::class)->appendVipDiscountVersion(a93Op($this), '20', 'Fixture rate');
    $this->booking = a93Create($this);
});
afterEach(fn () => CarbonImmutable::setTestNow());

function a93View($test, ?string $booking = null): array
{
    return $test->get('/admin/bookings/'.($booking ?? $test->booking).'/financials')->assertOk()->viewData('page')['props'];
}
function a93Input($test, array $changes = []): array
{
    return array_replace(['operation_key' => a93View($test)['operation_key'], 'amount' => '400.00',
        'payer' => 'Family payer, not traveler', 'bank_transaction' => 'verified-bank-001',
        'bank_reference' => 'Family holiday', 'evidence' => 'Checked bank statement against actual receipt',
        'received_at' => '2026-10-08T12:30:00+13:00'], $changes);
}
function a93Post($test, array $input, ?string $booking = null)
{
    return $test->post('/admin/bookings/'.($booking ?? $test->booking).'/payments', $input);
}

function a93rPath($t): string
{
    return '/admin/bookings/'.$t->booking.'/payments/'.$t->payment.'/participants/'.$t->participant.'/refund';
}
function a93rInput($t, array $changes = []): array
{
    $p = $t->get(a93rPath($t))->assertOk()->viewData('page')['props'];

    return array_replace(['operation_key' => $p['operation_key'], 'amount' => '100', 'decision_reference' => 'decision-one',
        'reason' => 'Cancelled traveler approved refund', 'evidence' => 'Original receipt and cancellation verified'], $changes);
}
function a93rAuthorize($t, array $changes = []): string
{
    $r = $t->post(a93rPath($t), a93rInput($t, $changes))->assertRedirect();

    return basename($r->headers->get('Location'));
}
function a93rShow($t, string $id): array
{
    return $t->get('/admin/bookings/'.$t->booking.'/refunds/'.$id)->assertOk()->viewData('page')['props'];
}
function a93rExecution($t, string $id, array $changes = []): array
{
    $p = a93rShow($t, $id);

    return array_replace(['operation_key' => $p['operation_key'], 'status' => 'Succeeded', 'amount' => '100',
        'bank_transaction' => 'outgoing-one', 'executed_at' => $p['now'], 'evidence' => 'Actual bank transfer verified'], $changes);
}
function a93rExecute($t, string $id, array $input, string $action = 'execution')
{
    return $t->post('/admin/bookings/'.$t->booking.'/refunds/'.$id.'/'.$action, $input);
}
function a93rSummary($t): array
{
    return $t->get('/admin/bookings/'.$t->booking.'/financials')->assertOk()->viewData('page')['props']['summary'];
}

function a93PrepareRefund($t): string
{
    a93Post($t, a93Input($t))->assertRedirect();
    $t->payment = DB::table('payments')->where('booking_id', $t->booking)->value('id');
    $t->participant = DB::table('booking_participants')->where('booking_id', $t->booking)->value('id');
    app(BookingService::class)->cancelParticipant(a93Op($t), $t->participant, 'Verified cancellation');

    return a93rAuthorize($t);
}
function a93Member($t): array
{
    $t->actingAs($t->member);
    $p = $t->get('/member/trips/'.$t->booking)->assertOk()->viewData('page')['props']['trip'];
    $t->actingAs($t->operator);

    return $p;
}
function a93Draft($t): array
{
    return ['mode' => 'member', 'input' => ['booker_travels' => true], 'command' => ['id' => $t->booking, 'departure_id' => $t->departure,
        'booker' => ['id' => $t->customer, 'name' => 'Foundation Customer'],
        'participants' => DB::table('booking_participants')->where('booking_id', $t->booking)->get(['id'])->map(fn ($r) => ['id' => $r->id])->all()]];
}
it('keeps zero partial multiple and excess cash facts consistent across Admin Member and retained receipt', function () {
    $receipt = app(CustomerBookingReceipt::class);
    expect(a93View($this)['summary']['cash_received'])->toBe('0.00')->and(a93Member($this)['payments']['received'])->toBe('0.00');
    expect($receipt->read(a93Draft($this))['cash'])->toBe(['received' => '0.00', 'actual_refunded' => '0.00']);
    foreach ([['200', 'one', '200.00'], ['560', 'two', '760.00'], ['40', 'three', '800.00']] as [$amount,$source,$total]) {
        a93Post($this, a93Input($this, ['amount' => $amount, 'bank_transaction' => $source]))->assertRedirect();
        expect(a93View($this)['summary']['cash_received'])->toBe($total)->and(a93Member($this)['payments']['received'])->toBe($total)
            ->and($receipt->read(a93Draft($this))['cash']['received'])->toBe($total);
    }
    expect(a93View($this)['summary'])->toMatchArray(['gross_total' => '760.00', 'overpaid' => '40.00']);
});
it('keeps pending authorization separate from executed and needs-review cash in every read', function () {
    $id = a93PrepareRefund($this);
    expect(a93Member($this)['payments']['actual_refunded'])->toBe('0.00')->and(a93View($this)['summary']['refund_reserved'])->toBe('100.00');
    a93rExecute($this, $id, a93rExecution($this, $id, ['amount' => '40']))->assertRedirect();
    expect(a93Member($this)['payments']['actual_refunded'])->toBe('40.00')
        ->and(app(CustomerBookingReceipt::class)->read(a93Draft($this))['cash'])->toBe(['received' => '400.00', 'actual_refunded' => '40.00']);
    expect(a93View($this)['summary'])->toMatchArray(['cash_refunded' => '40.00', 'net_cash_received' => '360.00', 'refund_reserved' => '60.00']);
    expect(a93rShow($this, $id)['refund']['review_required'])->toBeTrue();
});
it('retains a review indicator after a contradictory operation flash has expired', function () {
    $id = a93PrepareRefund($this);
    a93rExecute($this, $id, a93rExecution($this, $id))->assertRedirect();
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
    a93rExecute($this, $id, a93rExecution($this, $id, ['amount' => '99']), 'reconcile')->assertRedirect();
    a93rShow($this, $id);
    $p = a93rShow($this, $id);
    expect($p['result'])->toBeNull()->and($p['refund'])->toMatchArray(['status' => 'Succeeded', 'actual' => '100.00', 'review_required' => true]);
    expect($this->get('/admin/bookings/'.$this->booking.'/refunds')->assertOk()->viewData('page')['props']['history']['items'][0]['review_required'])->toBeTrue();
});
it('replays all three financial writes without duplicating facts audit or notifications', function () {
    $payment = a93Input($this);
    a93Post($this, $payment)->assertRedirect();
    $this->payment = DB::table('payments')->value('id');
    $this->participant = DB::table('booking_participants')->value('id');
    app(BookingService::class)->cancelParticipant(a93Op($this), $this->participant, 'Cancelled');
    $auth = a93rInput($this);
    $r = $this->post(a93rPath($this), $auth)->assertRedirect();
    $id = basename($r->headers->get('Location'));
    $execution = a93rExecution($this, $id);
    a93rExecute($this, $id, $execution)->assertRedirect();
    $before = [DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    a93Post($this, $payment)->assertRedirect();
    $this->post(a93rPath($this), $auth)->assertRedirect();
    a93rExecute($this, $id, $execution)->assertRedirect();
    expect([DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($before);
    expect(DB::table('payments')->count())->toBe(1)->and(DB::table('refunds')->count())->toBe(1);
    foreach (['payment.recorded', 'refund.authorized', 'refund.execution-recorded'] as $event) {
        $n = DB::table('notifications')->where('notification_type', $event)->sole();
        expect($n->recipient_customer_id)->toBe($this->customer)->and(json_decode($n->payload, true)['channel'])->toBe('in_app');
        $item = app(InboxRead::class)->detail($this->customer, $n->id)->toArray();
        expect($item['title'])->not->toBe('站内通知')->and(json_encode($item))->not->toContain('outgoing-one', 'source_key', 'Verified');
    }
});
it('preserves receipt and pricing facts through each cancellation path', function (string $kind) {
    $id = a93PrepareRefund($this);
    a93rExecute($this, $id, a93rExecution($this, $id))->assertRedirect();
    $payment = DB::table('payments')->sole();
    $refund = DB::table('refunds')->sole();
    $prices = a93Price($this->booking);
    match ($kind) {
        'booking' => app(BookingService::class)->cancelBooking(a93Op($this), $this->booking, 'Cancellation'),
        'participant' => app(BookingService::class)->cancelParticipant(a93Op($this), DB::table('booking_participants')->where('travel_status', 'Booked')->value('id'), 'Cancellation'),
        'departure' => app(TourService::class)->cancelDeparture(a93Op($this), $this->departure, 'Cancellation')
    };
    expect(DB::table('payments')->sole())->toEqual($payment)->and(DB::table('refunds')->sole())->toEqual($refund)->and(a93Price($this->booking))->toEqual($prices);
    expect(a93Member($this)['payments'])->toBe(['currency' => 'NZD', 'received' => '400.00', 'actual_refunded' => '100.00']);
})->with(['booking', 'participant', 'departure']);
it('keeps fresh financial reads bounded after multiple facts', function () {
    $id = a93PrepareRefund($this);
    a93rExecute($this, $id, a93rExecution($this, $id))->assertRedirect();
    $measure = function (Closure $read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $this->customer, initiatingAccountId: $this->member->id);
    $draft = a93Draft($this);
    $counts = ['financial' => $measure(fn () => app(BookingFinancialRead::class)->detail($this->booking, a93Op($this)->actor)),
        'refund_history' => $measure(fn () => app(RefundRead::class)->page($this->booking, 1)),
        'refund_detail' => $measure(fn () => app(RefundRead::class)->detail($this->booking, $id, 1)),
        'customer' => $measure(fn () => app(TripsRead::class)->detail($this->customer, $actor, $this->booking)),
        'receipt' => $measure(fn () => app(CustomerBookingReceipt::class)->read($draft))];
    expect($counts['financial'])->toBe(6)->and($counts['refund_history'])->toBe(3)->and($counts['refund_detail'])->toBe(5)->and($counts['customer'])->toBeLessThanOrEqual(7)->and($counts['receipt'])->toBe(3);
    file_put_contents('/tmp/a93-query-counts.json', json_encode($counts));
});
it('keeps financial internals and Admin mutations outside Customer scope', function () {
    $id = a93PrepareRefund($this);
    $input = a93rExecution($this, $id);
    $other = a93Create($this, 1);
    $this->post('/admin/bookings/'.$other.'/refunds/'.$id.'/execution', $input)->assertNotFound();
    $trip = a93Member($this);
    expect(json_encode($trip))->not->toContain('decision-one', 'Family payer', 'Foundation Operator', 'source_key', 'Original receipt');
    $this->actingAs($this->member);
    $this->get('/admin/bookings/'.$this->booking.'/financials')->assertForbidden();
    a93rExecute($this, $id, $input)->assertForbidden();
});
it('uses safe fixed notification wording without treating execution review as refund failure', function () {
    $id = a93PrepareRefund($this);
    a93rExecute($this, $id, a93rExecution($this, $id, ['amount' => '40']))->assertRedirect();
    $rows = app(InboxRead::class)->page($this->customer, 'all', 20, 1)['items'];
    expect(collect($rows)->pluck('title')->all())->toContain('收款记录更新', '退款已批准', '退款记录更新');
    expect(json_encode($rows, JSON_UNESCAPED_UNICODE))->not->toContain('退款失败', 'outgoing-one', '已核实汇出', 'execution_reference');
});
it('serializes Payment creation against refund authorization without expanding original source authority', function () {
    a93Post($this, a93Input($this))->assertRedirect();
    $participant = DB::table('booking_participants')->value('id');
    app(BookingService::class)->cancelParticipant(a93Op($this), $participant, 'Cancel');
    $payment = DB::table('payments')->value('id');
    $audit = DB::table('audit_logs')->where('action', 'participant.cancelled')->value('id');
    config(['database.connections.a93_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('a93_competitor');
    $other->statement("SET lock_timeout='100ms'");
    $evidence = new ServiceEvidence($other, new AuditWriter);
    $rival = new RefundService($evidence, new ServiceAccess, new FinancialContext(new PostgresLocks), new CashRecords($evidence, new AuditWriter, new NotificationService));
    $command = new RefundAuthorization($payment, $participant, new CashSource('decision', 'race'), '400', $audit, 'Approved', 'Verified');
    $op = a93Op($this);
    $blocked = false;
    DB::listen(function ($q) use ($rival, $command, $op, &$blocked) {
        if (! $blocked && $q->connectionName === 'pgsql_runtime' && str_starts_with($q->sql, 'insert into "payments"')) {
            $blocked = true;
            try {
                $rival->authorizeRefund($op, $command);
                test()->fail('Financial lock bypassed');
            } catch (QueryException $e) {
                expect($e->errorInfo[0])->toBe('55P03');
            }
        }
    });
    app(PaymentService::class)->recordReceipt(a93Op($this), new ReceiptInput($this->booking, new CashSource('bank', 'new-receipt'), '50', CarbonImmutable::now(), 'Verified', payerDescription: 'Payer'));
    $rival->authorizeRefund($op, $command);
    expect($blocked)->toBeTrue()->and(a93View($this)['summary'])->toMatchArray(['cash_received' => '450.00', 'refund_reserved' => '400.00']);
    expect(fn () => $rival->authorizeRefund(a93Op($this), new RefundAuthorization($payment, $participant, new CashSource('decision', 'excess'), '1', $audit, 'Approved', 'Verified')))->toThrow(ApplicationError::class, 'refund_exceeds_receipt');
});
