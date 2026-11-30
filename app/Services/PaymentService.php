<?php

namespace App\Services;

use App\Enums\AuditActorKind;
use App\Models\Payment;
use App\Support\Financial\CashRecords;
use App\Support\Financial\FinancialContext;
use App\Support\Financial\ReceiptInput;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final readonly class PaymentService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access,
        private FinancialContext $context, private CashRecords $records) {}

    public function recordReceipt(OperationContext $operation, ReceiptInput $receipt): Payment
    {
        $ids = new OperationIds;
        $intent = $receipt->json();
        $input = $this->evidence->input($operation, $intent);

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($receipt, $ids, $intent, $input) {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $booking = $this->context->lock($scope, $receipt->bookingId, $receipt->payerCustomerId);
            $operator = $this->access->admin($db, $scope->operation->actor);
            $replay = $this->evidence->replay($scope, SourceType::Booking, $booking->id, 'payment.recorded', $input);
            if ($replay !== null) {
                return Payment::on($db->getName())->findOrFail($replay->id);
            }
            $source = $receipt->source->key('receipt');
            $existing = $db->table('payments')->where('source_key', $source)->first();
            $created = false;
            if ($existing === null) {
                // A legacy/other-source matching bank identity needs review, not another receipt.
                if ($db->table('payments')->where('receipt_reference', $receipt->source->reference)->exists()) {
                    throw new ApplicationError('receipt_source_requires_review');
                }
                $now = $scope->operation->clock->now()->utc();
                if ($receipt->receivedAt > $now) {
                    throw new ApplicationError('future_receipt');
                }
                $id = $ids->for('payment');
                $created = $db->table('payments')->insertOrIgnore([
                    'id' => $id, 'booking_id' => $booking->id, 'payer_customer_id' => $receipt->payerCustomerId,
                    'payer_description' => $receipt->payerDescription, 'amount_received' => $receipt->amount, 'currency' => 'NZD', 'method' => 'bank_transfer',
                    'receipt_reference' => $receipt->source->reference, 'received_at' => $receipt->receivedAt->utc()->format('Y-m-d H:i:s.uP'),
                    'confirmed_by' => $operator, 'confirmed_at' => $now->format('Y-m-d H:i:s.uP'),
                    'operation_key' => $scope->operation->operationKey, 'source_key' => $source,
                ]) === 1;
                $existing = $db->table('payments')->where('source_key', $source)->first();
                if ($created) {
                    $this->records->establishSource($scope, $ids, new SourceReference(SourceType::Payment, $existing->id), 'payment.source', $intent);
                }
            }
            if (! $created) {
                $this->records->sourceReplay($scope, SourceType::Payment, $existing->id, 'payment.source', $intent);
            }
            $this->records->finish($scope, $ids, new SourceReference(SourceType::Booking, $booking->id), 'payment.recorded', $input,
                (object) ['id' => $existing->id], $receipt->evidence, $booking->booker_customer_id, $created);

            return Payment::on($db->getName())->findOrFail($existing->id);
        });
    }

    /** Factual Booking totals only; no paid/debt labels or per-traveler receipt allocation. */
    public function paymentSummary(ActorContext $actor, string $bookingId): stdClass
    {
        if (! Str::isUuid($bookingId)) {
            throw new InvalidArgumentException('Booking identity must be a UUID.');
        }
        $db = $this->evidence->db;
        if ($actor->kind === AuditActorKind::Operator) {
            $this->access->admin($db, $actor);
        } else {
            if ($actor->initiatingCustomerId === null) {
                throw new ApplicationError('forbidden');
            }
            $this->access->customer($db, $actor, $actor->initiatingCustomerId);
        }
        // Authorization predicate and all financial aggregates share one PostgreSQL statement snapshot.
        $row = $db->selectOne(<<<'SQL'
WITH authorized AS (
 SELECT id FROM bookings WHERE id=?::uuid AND (?::boolean OR booker_customer_id=?::uuid)
), p AS (SELECT * FROM payments WHERE booking_id IN (SELECT id FROM authorized)),
r AS (SELECT * FROM refunds WHERE booking_id IN (SELECT id FROM authorized))
SELECT (SELECT id FROM authorized) AS booking_id,
 (SELECT count(*) FROM p) AS receipt_count,
 (SELECT coalesce(sum(amount_received),0.00)::text FROM p) AS received,
 (SELECT coalesce(sum(actual_cash_refund_amount),0.00)::text FROM r) AS actual_refunded,
 (SELECT coalesce(sum(CASE WHEN status<>'Succeeded' THEN greatest(confirmed_cash_refund_amount-coalesce(actual_cash_refund_amount,0),0) ELSE 0 END),0.00)::text FROM r) AS reserved,
 (SELECT coalesce(jsonb_object_agg(status,n),'{}'::jsonb)::text FROM (SELECT status,count(*) AS n FROM r GROUP BY status) s) AS refund_statuses
SQL, [$bookingId, $actor->kind === AuditActorKind::Operator, $actor->initiatingCustomerId]);
        if ($row->booking_id === null) {
            throw new ApplicationError('booking_not_accessible');
        }

        return (object) ['booking_id' => $row->booking_id, 'currency' => 'NZD', 'receipt_count' => (int) $row->receipt_count,
            'received' => (string) BigDecimal::of($row->received)->toScale(2), 'actual_refunded' => (string) BigDecimal::of($row->actual_refunded)->toScale(2), 'reserved' => (string) BigDecimal::of($row->reserved)->toScale(2),
            'refund_statuses' => json_decode($row->refund_statuses, false, 512, JSON_THROW_ON_ERROR)];
    }
}
