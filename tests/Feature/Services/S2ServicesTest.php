<?php

use App\Enums\AuditActorKind;
use App\Enums\ProcessingStatus;
use App\Services\NotificationService;
use App\Services\PaymentService;
use App\Services\RefundService;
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
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses()->group('services', 's2');

function s2Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function s2Booking(string $operator): array
{
    $customer = s2Insert('customers', ['display_name' => 'Guest traveler']);
    $tour = s2Insert('tours', ['title' => 'Fixture trip']);
    $departure = s2Insert('departures', ['tour_id' => $tour, 'starts_at' => '2026-09-26T22:00Z', 'ends_at' => '2026-09-27T06:00Z',
        'start_date' => '2026-09-27', 'end_date' => '2026-09-27', 'status' => 'Published']);
    $booking = s2Insert('bookings', ['departure_id' => $departure, 'booker_customer_id' => $customer, 'status' => 'Pending']);
    $participant = s2Insert('booking_participants', ['booking_id' => $booking, 'customer_id' => $customer, 'participant_identity_snapshot' => 'Verified Guest',
        'travel_status' => 'Cancelled', 'status_recorded_at' => '2026-09-14T00:00Z', 'tour_fee_amount' => '100', 'ticket_fee_amount' => '20',
        'cash_amount' => '120', 'suns_used_total' => 0, 'sun_discount_amount_total' => '0', 'price_snapshot_at' => '2026-09-01T00:00Z', 'currency' => 'NZD']);
    $audit = s2Insert('audit_logs', ['entity_type' => 'BookingParticipant', 'entity_id' => $participant, 'action' => 'cancel',
        'before_values' => json_encode(['travel_status' => 'Booked']), 'after_values' => json_encode(['travel_status' => 'Cancelled']),
        'performed_by' => $operator, 'actor_kind' => 'Operator', 'performed_at' => '2026-09-14T00:00Z', 'reason' => 'Approved ordinary cancellation', 'operation_key' => (string) Str::uuid()]);

    return compact('customer', 'tour', 'departure', 'booking', 'participant', 'audit');
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('S2 requires isolated owner setup.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    $this->db = DB::connection();
    $this->clock = new class implements Clock
    {
        public CarbonImmutable $at;

        public function __construct()
        {
            $this->at = CarbonImmutable::parse('2026-09-15T00:00:00Z');
        }

        public function now(): CarbonImmutable
        {
            return $this->at;
        }
    };
    $this->operator = s2Insert('operators', ['display_name' => 'Authorized Admin', 'role_reference' => 'Admin']);
    $this->actor = new ActorContext(AuditActorKind::Operator, $this->operator);
    $this->op = fn (?string $key = null, ?ActorContext $actor = null) => new OperationContext($key ?? (string) Str::uuid(), $actor ?? $this->actor,
        's2-v1', new JsonObject((object) []), $this->clock);
    $this->f = s2Booking($this->operator);
    $this->payments = app(PaymentService::class);
    $this->refunds = app(RefundService::class);
    $this->receiptInput = fn ($amount = '120.00', ?CashSource $source = null, ?array $fixture = null) => new ReceiptInput(($fixture ?? $this->f)['booking'],
        $source ?? new CashSource('bank-account-A', (string) Str::uuid()), $amount, CarbonImmutable::parse('2026-09-13T00:00Z'), 'Verified statement row', payerDescription: 'Verified payer without CRM account');
    $this->receipt = fn ($amount = '120.00') => $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)($amount));
    $this->authorization = fn (string $payment, $amount = '60.00', ?CashSource $source = null, ?array $fixture = null) => new RefundAuthorization($payment,
        ($fixture ?? $this->f)['participant'], $source ?? new CashSource('approved-cash-decision', (string) Str::uuid()), $amount,
        ($fixture ?? $this->f)['audit'], 'Explicit cash decision', 'Verified original receipt for this cancelled traveler');
    $this->authorize = fn (string $payment, $amount = '60.00') => $this->refunds->authorizeRefund(($this->op)(), ($this->authorization)($payment, $amount));
    $this->execution = fn ($amount = '60.00', ?CashSource $source = null) => new RefundExecution(ProcessingStatus::Succeeded, 'Verified actual bank outcome', $amount,
        $source ?? new CashSource('refund-bank-account', (string) Str::uuid()), $this->clock->at);
});

afterEach(function () {
    DB::purge('s2_competitor');
});

it('records immutable exact receipt and provenance without booking or reward side effects', function () {
    Queue::fake();
    Mail::fake();
    $input = ($this->receiptInput)('0.10');
    $payment = $this->payments->recordReceipt(($this->op)(), $input);
    expect($payment->amount_received)->toBe('0.10')->and($payment->currency)->toBe('NZD')->and($payment->method)->toBe('bank_transfer')
        ->and($payment->payer_customer_id)->toBeNull()->and($payment->received_at->toIso8601String())->toBe('2026-09-13T00:00:00+00:00')
        ->and($payment->confirmed_at->toIso8601String())->toBe('2026-09-15T00:00:00+00:00')
        ->and(DB::table('bookings')->value('status'))->toBe('Pending')->and(DB::table('audit_logs')->where('action', 'payment.source')->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe(1);
    foreach (['sun_transactions', 'sun_returns', 'membership_history', 'referral_reward_events'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    $payload = json_decode(DB::table('notifications')->value('payload'));
    expect(property_exists($payload, 'amount'))->toBeFalse()->and(property_exists($payload, 'payer_description'))->toBeFalse();
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
});

it('replays receipt source and operation independently and rejects conflicting reuse', function () {
    $op = ($this->op)();
    $source = new CashSource('bank-A', 'statement-row-1');
    $input = ($this->receiptInput)('120', $source);
    $first = $this->payments->recordReceipt($op, $input);
    $this->clock->at = $this->clock->at->addDay();
    expect($this->payments->recordReceipt($op, $input)->id)->toBe($first->id)
        ->and($this->payments->recordReceipt(($this->op)(), $input)->id)->toBe($first->id)
        ->and(DB::table('payments')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
    expect(fn () => $this->payments->recordReceipt($op, ($this->receiptInput)('121', $source)))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)('121', $source)))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)('120', new CashSource('bank-B', 'statement-row-1')));
    expect(DB::table('payments')->count())->toBe(2);
});

it('rejects cross-Booking source reuse and accepts a separately identified payer', function () {
    $other = s2Booking($this->operator);
    $source = new CashSource('bank-A', 'unique-row');
    $first = $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)('10', $source));
    expect(fn () => $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)('10', $source, $other)))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $payer = s2Insert('customers', ['display_name' => 'Separate payer']);
    $input = new ReceiptInput($this->f['booking'], new CashSource('bank-A', 'another-row'), '3.25', $this->clock->at, 'Verified payer', $payer);
    expect($this->payments->recordReceipt(($this->op)(), $input)->payer_customer_id)->toBe($payer)
        ->and(DB::table('bookings')->where('id', $this->f['booking'])->value('booker_customer_id'))->toBe($this->f['customer']);
});

it('returns internally consistent exact factual summaries without mutating or labeling payment policy', function () {
    $zero = $this->payments->paymentSummary($this->actor, $this->f['booking']);
    expect($zero->received)->toBe('0.00')->and($zero->reserved)->toBe('0.00')->and($zero->receipt_count)->toBe(0);
    $p = ($this->receipt)('100.10');
    ($this->receipt)('0.20');
    $r = ($this->authorize)($p->id, '20.05');
    $this->refunds->recordExecution(($this->op)(), $r->id, ($this->execution)('10.05'));
    $before = [DB::table('audit_logs')->count(), DB::table('notifications')->count()];
    $summary = $this->payments->paymentSummary($this->actor, $this->f['booking']);
    expect($summary->received)->toBe('100.30')->and($summary->actual_refunded)->toBe('10.05')->and($summary->reserved)->toBe('10.00')
        ->and($summary->refund_statuses->NeedsReview)->toBe(1)->and($summary->receipt_count)->toBe(2)
        ->and(property_exists($summary, 'payment_status'))->toBeFalse()->and(property_exists($summary, 'outstanding'))->toBeFalse()
        ->and([DB::table('audit_logs')->count(), DB::table('notifications')->count()])->toBe($before);
});

it('restricts detailed mutations to Admin and summary access to authorized booking scope', function () {
    $unrelated = s2Insert('customers', ['display_name' => 'Registered stranger', 'registered_at' => '2026-09-01T00:00Z', 'member_status' => 'Active', 'registration_source' => 'Verified']);
    $account = s2Insert('auth_accounts', ['customer_id' => $unrelated, 'email' => 'other@example.test', 'password' => 'fixture', 'email_verified_at' => '2026-09-01T00:00Z']);
    $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $unrelated, initiatingAccountId: $account);
    expect(fn () => $this->payments->paymentSummary($actor, $this->f['booking']))->toThrow(ApplicationError::class, 'booking_not_accessible');
    expect(fn () => $this->payments->recordReceipt(($this->op)(actor: $actor), ($this->receiptInput)()))->toThrow(ApplicationError::class, 'forbidden');
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    DB::table('operators')->where('id', $this->operator)->update(['role_reference' => 'Guide']);
    foreach ([fn () => $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)()),
        fn () => $this->refunds->authorizeRefund(($this->op)(), ($this->authorization)($p->id)),
        fn () => $this->refunds->recordExecution(($this->op)(), $r->id, ($this->execution)()),
        fn () => $this->refunds->reconcileExecution(($this->op)(), $r->id, ($this->execution)())] as $call) {
        expect($call)->toThrow(ApplicationError::class, 'forbidden');
    }
});

it('authorizes explicit cash only including zero and enforces the receipt boundary', function () {
    $p = ($this->receipt)();
    $op = ($this->op)();
    $command = ($this->authorization)($p->id, '100');
    $r = $this->refunds->authorizeRefund($op, $command);
    expect($r->outcome)->toBe('Authorized')->and(DB::table('refunds')->where('id', $r->id)->value('status'))->toBe('Pending')
        ->and(DB::table('refunds')->where('id', $r->id)->value('actual_cash_refund_amount'))->toBeNull();
    expect($this->refunds->authorizeRefund($op, $command))->toEqual($r)
        ->and($this->refunds->authorizeRefund(($this->op)(), $command))->toEqual($r);
    ($this->authorize)($p->id, '20');
    ($this->authorize)($p->id, '0');
    expect(fn () => ($this->authorize)($p->id, '0.01'))->toThrow(ApplicationError::class, 'refund_exceeds_receipt');
    expect(DB::table('refunds')->count())->toBe(3)->and(DB::table('payments')->count())->toBe(1)->and(DB::table('sun_returns')->count())->toBe(0);
    $changed = new RefundAuthorization($p->id, $this->f['participant'], $command->source, '90', $this->f['audit'], 'Explicit cash decision', 'Verified original receipt for this cancelled traveler');
    expect(fn () => $this->refunds->authorizeRefund($op, $changed))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('rejects missing cancellation proof wrong participant ownership and late ordinary authorization', function () {
    $p = ($this->receipt)();
    $other = s2Booking($this->operator);
    expect(fn () => $this->refunds->authorizeRefund(($this->op)(), ($this->authorization)($p->id, '10', fixture: $other)))->toThrow(ApplicationError::class, 'refund_ownership_conflict');
    $bad = new RefundAuthorization($p->id, $this->f['participant'], new CashSource('decision', 'missing-audit'), '10', (string) Str::uuid(), 'Explicit', 'Verified source');
    expect(fn () => $this->refunds->authorizeRefund(($this->op)(), $bad))->toThrow(ApplicationError::class, 'cancellation_evidence_requires_review');
    $this->clock->at = CarbonImmutable::parse('2026-09-26T22:00Z');
    expect(fn () => ($this->authorize)($p->id, '10'))->toThrow(ApplicationError::class, 'ordinary_refund_not_authorized');
    expect(DB::table('refunds')->count())->toBe(0);
});

it('records successful execution once preserves payment and rejects duplicate external identity', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    $op = ($this->op)();
    $execution = ($this->execution)();
    $result = $this->refunds->recordExecution($op, $r->id, $execution);
    expect($result->status)->toBe('Succeeded')->and($result->actual_cash_refund_amount)->toBe('60.00');
    $count = DB::table('notifications')->count();
    expect($this->refunds->recordExecution($op, $r->id, $execution))->toEqual($result)
        ->and($this->refunds->recordExecution(($this->op)(), $r->id, $execution))->toEqual($result)
        ->and(DB::table('notifications')->count())->toBe($count);
    $other = ($this->authorize)($p->id);
    expect(fn () => $this->refunds->recordExecution(($this->op)(), $other->id, $execution))->toThrow(ApplicationError::class, 'execution_identity_conflict');
    expect(DB::table('refunds')->where('id', $other->id)->value('actual_cash_refund_amount'))->toBeNull()
        ->and(DB::table('payments')->value('amount_received'))->toBe('120.00');
    expect(fn () => $this->refunds->recordExecution($op, $r->id, ($this->execution)('59')))->toThrow(ApplicationError::class, 'idempotency_conflict');
});

it('keeps failed and unknown decisions reserved and reconciles matching evidence on the same row', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id, '120');
    $unknown = new RefundExecution(ProcessingStatus::NeedsReview, 'Bank result not yet known');
    $op = ($this->op)();
    $pending = $this->refunds->recordExecution($op, $r->id, $unknown);
    expect($pending->status)->toBe('NeedsReview')->and($pending->actual_cash_refund_amount)->toBeNull();
    $this->refunds->reconcileExecution(($this->op)(), $r->id, new RefundExecution(ProcessingStatus::Failed, 'Bank verified no success'));
    expect(fn () => ($this->authorize)($p->id, '0.01'))->toThrow(ApplicationError::class, 'refund_exceeds_receipt');
    $this->clock->at = $this->clock->at->addDay();
    $reconcileOp = ($this->op)();
    $actual = ($this->execution)('120');
    $result = $this->refunds->reconcileExecution($reconcileOp, $r->id, $actual);
    expect($result->status)->toBe('Succeeded')->and($this->refunds->reconcileExecution($reconcileOp, $r->id, $actual))->toEqual($result)
        ->and($this->refunds->recordExecution($op, $r->id, $unknown))->toEqual($pending)
        ->and(DB::table('refunds')->count())->toBe(1)->and($this->payments->paymentSummary($this->actor, $this->f['booking'])->reserved)->toBe('0.00');
});

it('preserves mismatches for review and refuses to rewrite original financial evidence', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id, '60');
    $mismatch = ($this->execution)('50');
    $result = $this->refunds->recordExecution(($this->op)(), $r->id, $mismatch);
    expect($result->status)->toBe('NeedsReview')->and($result->actual_cash_refund_amount)->toBe('50.00');
    $same = $this->refunds->reconcileExecution(($this->op)(), $r->id, $mismatch);
    expect($same->status)->toBe('NeedsReview');
    $op = ($this->op)();
    $contrary = ($this->execution)('60', $mismatch->source);
    $held = $this->refunds->reconcileExecution($op, $r->id, $contrary);
    expect($held->outcome)->toBe('NeedsReview')->and($held->reason)->toBe('immutable_execution_evidence')
        ->and($held->actual_cash_refund_amount)->toBe('50.00')->and($this->refunds->reconcileExecution($op, $r->id, $contrary))->toEqual($held)
        ->and(DB::table('refunds')->value('confirmed_cash_refund_amount'))->toBe('60.00')
        ->and($this->payments->paymentSummary($this->actor, $this->f['booking'])->reserved)->toBe('10.00');
});

it('holds an execution outside receipt limits without overwriting facts or releasing the reservation', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id, '120');
    $result = $this->refunds->reconcileExecution(($this->op)(), $r->id, ($this->execution)('121'));
    expect($result->outcome)->toBe('NeedsReview')->and($result->reason)->toBe('execution_exceeds_receipt')
        ->and(DB::table('refunds')->value('actual_cash_refund_amount'))->toBeNull()
        ->and($this->payments->paymentSummary($this->actor, $this->f['booking'])->reserved)->toBe('120.00');
    $audit = json_decode(DB::table('audit_logs')->where('action', 'refund.reconciled')->value('after_values'));
    expect($audit->request->arguments->execution->actual_cash_refund_amount)->toBe('121.00');
});

it('permits delayed reconciliation of an original predeparture decision without a new cancellation', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    $execution = ($this->execution)();
    $this->clock->at = CarbonImmutable::parse('2026-10-01T00:00Z');
    DB::table('departures')->where('id', $this->f['departure'])->update(['status' => 'InProgress']);
    expect($this->refunds->reconcileExecution(($this->op)(), $r->id, $execution)->status)->toBe('Succeeded');
    expect(fn () => ($this->authorize)($p->id, '1'))->toThrow(ApplicationError::class, 'ordinary_refund_not_authorized');
});

it('rolls back each financial mutation with its audit and outbox on persistence failure', function (string $operation) {
    $p = $operation === 'receipt' ? null : ($this->receipt)();
    $r = in_array($operation, ['execution', 'reconciliation'], true) ? ($this->authorize)($p->id) : null;
    $before = [];
    foreach (['payments', 'refunds', 'audit_logs', 'notifications'] as $table) {
        $before[$table] = DB::table($table)->count();
    }
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            throw new RuntimeException('outbox failed');
        }
    });
    $call = match ($operation) {
        'receipt' => fn () => ($this->receipt)(),
        'authorization' => fn () => ($this->authorize)($p->id),
        'execution' => fn () => $this->refunds->recordExecution(($this->op)(), $r->id, ($this->execution)()),
        'reconciliation' => fn () => $this->refunds->reconcileExecution(($this->op)(), $r->id, ($this->execution)()),
    };
    expect($call)->toThrow(RuntimeException::class, 'outbox failed');
    foreach ($before as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
    if ($r !== null) {
        expect(DB::table('refunds')->value('status'))->toBe('Pending')->and(DB::table('refunds')->value('actual_cash_refund_amount'))->toBeNull();
    }
})->with(['receipt', 'authorization', 'execution', 'reconciliation']);

it('uses restricted runtime locks for the setting Customer Booking and protected Payment', function () {
    $p = ($this->receipt)();
    config(['database.connections.s2_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s2_competitor');
    $observed = false;
    DB::listen(function ($query) use ($other, &$observed, $p) {
        if (str_starts_with($query->sql, 'insert into "refunds"') && $query->connectionName === 'pgsql_runtime') {
            $other->beginTransaction();
            try {
                expect($other->selectOne("SELECT pg_try_advisory_xact_lock(hashtextextended('tourism.schema.setting.sun_nzd_value',0)) AS acquired")->acquired)->toBeFalse();
            } finally {
                $other->rollBack();
            }
            foreach (['customers' => $this->f['customer'], 'bookings' => $this->f['booking']] as $table => $id) {
                $other->beginTransaction();
                try {
                    expect(fn () => $other->table($table)->where('id', $id)->lock('FOR UPDATE NOWAIT')->first())->toThrow(QueryException::class);
                } finally {
                    $other->rollBack();
                }
            }
            // Owner used solely to probe the lock already acquired by the runtime's reviewed guard.
            DB::connection('pgsql')->beginTransaction();
            try {
                expect(fn () => DB::connection('pgsql')->select('SELECT id FROM payments WHERE id=? FOR UPDATE NOWAIT', [$p->id]))->toThrow(QueryException::class);
            } finally {
                DB::connection('pgsql')->rollBack();
            }
            $observed = true;
        }
    });
    ($this->authorize)($p->id);
    expect($observed)->toBeTrue();
});

it('lets deferred guards abort a transaction and roll back its apparently completed writes', function () {
    $p = ($this->receipt)('120');
    $mutated = false;
    DB::listen(function ($query) use (&$mutated) {
        if (! $mutated && str_starts_with($query->sql, 'insert into "refunds"') && $query->connectionName === 'pgsql_runtime') {
            $mutated = true;
            // Inject another runtime write in the same transaction to exercise the actual deferred COMMIT guard.
            $row = DB::table('refunds')->first();
            DB::table('refunds')->insert(['id' => (string) Str::uuid(), 'booking_id' => $row->booking_id, 'payment_id' => $row->payment_id, 'participant_id' => $row->participant_id,
                'confirmed_cash_refund_amount' => '100', 'confirmed_by' => $this->operator, 'confirmed_at' => $this->clock->at, 'reason' => 'Deferred failure fixture', 'status' => 'Pending', 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid()]);
        }
    });
    $audit = DB::table('audit_logs')->count();
    $notifications = DB::table('notifications')->count();
    expect(fn () => ($this->authorize)($p->id, '60'))->toThrow(PDOException::class);
    expect($mutated)->toBeTrue()->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe($audit)->and(DB::table('notifications')->count())->toBe($notifications);
});

it('retains PostgreSQL financial immutability and rejects nested transaction owners', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    expect(fn () => DB::table('payments')->where('id', $p->id)->update(['amount_received' => '99']))->toThrow(QueryException::class);
    expect(fn () => DB::table('refunds')->where('id', $r->id)->update(['confirmed_cash_refund_amount' => '99']))->toThrow(QueryException::class);
    expect(fn () => (new Transactions($this->db))->run(($this->op)(), fn () => ($this->receipt)()))->toThrow(LogicException::class);
});

it('serializes competing runtime service decisions then rechecks the committed remainder', function () {
    $payment = ($this->receipt)('100');
    config(['database.connections.s2_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s2_competitor');
    $other->statement("SET lock_timeout='100ms'");
    $evidence = new ServiceEvidence($other, new AuditWriter);
    $rival = new RefundService($evidence, new ServiceAccess,
        new FinancialContext(new PostgresLocks),
        new CashRecords($evidence, new AuditWriter, new NotificationService));
    $rivalCommand = ($this->authorization)($payment->id, '60');
    $rivalOperation = ($this->op)();
    $contended = false;
    DB::listen(function ($query) use ($rival, $rivalCommand, $rivalOperation, &$contended) {
        if (! $contended && $query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "refunds"')) {
            $contended = true;
            try {
                $rival->authorizeRefund($rivalOperation, $rivalCommand);
                test()->fail('Concurrent service bypassed locked context.');
            } catch (QueryException $error) {
                expect($error->errorInfo[0])->toBe('55P03');
            }
        }
    });
    ($this->authorize)($payment->id, '60');
    expect($contended)->toBeTrue();
    expect(fn () => $rival->authorizeRefund($rivalOperation, $rivalCommand))->toThrow(ApplicationError::class, 'refund_exceeds_receipt');
    expect(DB::table('refunds')->count())->toBe(1)->and(DB::table('refunds')->value('confirmed_cash_refund_amount'))->toBe('60.00')
        ->and($other->transactionLevel())->toBe(0);
});

it('arbitrates cross-Booking external execution claims using the existing unique audit identity', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    $other = s2Booking($this->operator);
    $otherPayment = $this->payments->recordReceipt(($this->op)(), ($this->receiptInput)('120', fixture: $other));
    $otherRefund = $this->refunds->authorizeRefund(($this->op)(), ($this->authorization)($otherPayment->id, '60', fixture: $other));
    $source = new CashSource('bank-outgoing', 'one-real-transfer');
    // Simulate an earlier partial recording with only source identity; global claim remains authoritative.
    $this->refunds->recordExecution(($this->op)(), $r->id, new RefundExecution(ProcessingStatus::NeedsReview, 'Reference known, amount still being verified', source: $source));
    expect(fn () => $this->refunds->recordExecution(($this->op)(), $otherRefund->id, ($this->execution)('60', $source)))->toThrow(ApplicationError::class, 'execution_identity_conflict');
    expect($this->refunds->reconcileExecution(($this->op)(), $r->id, ($this->execution)('60', $source))->status)->toBe('Succeeded')
        ->and(DB::table('refunds')->where('id', $otherRefund->id)->value('status'))->toBe('Pending');
    expect(DB::table('audit_logs')->where('action', 'refund.execution-source')->count())->toBe(1);
});

it('records exact before and after execution evidence and keeps successful results immutable', function () {
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    $this->refunds->recordExecution(($this->op)(), $r->id, ($this->execution)());
    $audit = DB::table('audit_logs')->where('action', 'refund.result-change')->first();
    expect(json_decode($audit->before_values)->status)->toBe('Pending')
        ->and(json_decode($audit->after_values)->status)->toBe('Succeeded')
        ->and(json_decode($audit->before_values)->actual_cash_refund_amount)->toBeNull()
        ->and(json_decode($audit->after_values)->actual_cash_refund_amount)->toBe('60.00');
    $held = $this->refunds->reconcileExecution(($this->op)(), $r->id, new RefundExecution(ProcessingStatus::Failed, 'Contrary evidence requires review'));
    expect($held->outcome)->toBe('NeedsReview')->and($held->status)->toBe('Succeeded')->and($held->reason)->toBe('successful_execution_immutable');
});

it('retries an entire receipt transaction with the original UUID and one committed outbox occurrence', function () {
    $attempts = 0;
    $ids = [];
    DB::listen(function ($query) use (&$attempts, &$ids) {
        if ($query->connectionName === 'pgsql_runtime' && str_starts_with($query->sql, 'insert into "payments"')) {
            $ids[] = $query->bindings[0];
            $attempts++;
            if ($attempts < 3) {
                $query->connection->statement("DO $$ BEGIN RAISE EXCEPTION 'retry fixture' USING ERRCODE='40001'; END $$");
            }
        }
    });
    $p = ($this->receipt)();
    expect($attempts)->toBe(3)->and(array_unique($ids))->toBe([$p->id])
        ->and(DB::table('payments')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
});

it('keeps large aggregate totals exact beyond the precision of an individual receipt', function () {
    ($this->receipt)('999999999999.99');
    ($this->receipt)('999999999999.99');
    $summary = $this->payments->paymentSummary($this->actor, $this->f['booking']);
    expect($summary->received)->toBe('1999999999999.98')->and($summary->actual_refunded)->toBe('0.00')->and($summary->reserved)->toBe('0.00');
});

it('rejects nonexistent sources and future evidence without creating financial records', function () {
    $unknown = new RefundAuthorization((string) Str::uuid(), $this->f['participant'], new CashSource('decision', 'unknown'), '1', $this->f['audit'], 'Explicit', 'Verified');
    expect(fn () => $this->refunds->authorizeRefund(($this->op)(), $unknown))->toThrow(ApplicationError::class, 'payment_not_found');
    $future = new ReceiptInput($this->f['booking'], new CashSource('bank', 'future'), '1', $this->clock->at->addDay(), 'Verified', payerDescription: 'Payer');
    expect(fn () => $this->payments->recordReceipt(($this->op)(), $future))->toThrow(ApplicationError::class, 'future_receipt');
    $p = ($this->receipt)();
    $r = ($this->authorize)($p->id);
    $futureExecution = new RefundExecution(ProcessingStatus::Succeeded, 'Future', '60', new CashSource('bank', 'future-out'), $this->clock->at->addDay());
    expect(fn () => $this->refunds->recordExecution(($this->op)(), $r->id, $futureExecution))->toThrow(ApplicationError::class, 'invalid_execution_chronology');
    expect(DB::table('refunds')->value('status'))->toBe('Pending');
});
