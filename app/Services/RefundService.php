<?php

namespace App\Services;

use App\Support\Financial\CashRecords;
use App\Support\Financial\FinancialContext;
use App\Support\Financial\RefundAuthorization;
use App\Support\Financial\RefundExecution;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final readonly class RefundService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access,
        private FinancialContext $context, private CashRecords $records) {}

    public function authorizeRefund(OperationContext $operation, RefundAuthorization $command): stdClass
    {
        $ids = new OperationIds;
        $intent = $command->json();
        $input = $this->evidence->input($operation, $intent);

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($command, $ids, $intent, $input) {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $payment = $db->table('payments')->where('id', $command->paymentId)->first();
            if ($payment === null) {
                throw new ApplicationError('payment_not_found');
            }
            $booking = $this->context->lock($scope, $payment->booking_id);
            $operator = $this->access->admin($db, $scope->operation->actor);
            $replay = $this->evidence->replay($scope, SourceType::Booking, $booking->id, 'refund.authorized', $input);
            if ($replay !== null) {
                return $replay;
            }
            $source = $command->source->key('refund-decision');
            $row = $db->table('refunds')->where('source_key', $source)->first();
            $created = false;
            if ($row === null) {
                $now = $scope->operation->clock->now()->utc();
                $this->cancellation($scope, $booking, strtolower($command->participantId), strtolower($command->cancellationAuditId), $now, true);
                if ($this->records->consumed($scope, $payment->id)->plus($command->amount)->isGreaterThan($payment->amount_received)) {
                    throw new ApplicationError('refund_exceeds_receipt');
                }
                $created = $db->table('refunds')->insertOrIgnore([
                    'id' => $ids->for('refund'), 'booking_id' => $booking->id, 'payment_id' => $payment->id,
                    'participant_id' => $command->participantId, 'suggested_cash_refund_amount' => $command->suggestedAmount,
                    'confirmed_cash_refund_amount' => $command->amount, 'confirmed_by' => $operator, 'confirmed_at' => $now->format('Y-m-d H:i:s.uP'),
                    'reason' => $command->reason, 'status' => 'Pending', 'operation_key' => $scope->operation->operationKey, 'source_key' => $source,
                ]) === 1;
                $row = $db->table('refunds')->where('source_key', $source)->first();
                if ($created) {
                    $this->records->establishSource($scope, $ids, new SourceReference(SourceType::Refund, $row->id), 'refund.source', $intent);
                }
            }
            if (! $created) {
                $this->records->sourceReplay($scope, SourceType::Refund, $row->id, 'refund.source', $intent);
            }

            // Authorization remains a decision, even when a later execution has already occurred.
            return $this->records->finish($scope, $ids, new SourceReference(SourceType::Booking, $booking->id), 'refund.authorized', $input,
                (object) ['id' => $row->id, 'outcome' => 'Authorized', 'confirmed_cash_refund_amount' => $row->confirmed_cash_refund_amount],
                $command->reason, $booking->booker_customer_id, $created);
        });
    }

    public function recordExecution(OperationContext $operation, string $refundId, RefundExecution $execution): stdClass
    {
        return $this->record($operation, $refundId, $execution, 'refund.execution-recorded');
    }

    public function reconcileExecution(OperationContext $operation, string $refundId, RefundExecution $execution): stdClass
    {
        return $this->record($operation, $refundId, $execution, 'refund.reconciled');
    }

    /** Both entry points own their transaction; neither calls the other public owner. */
    private function record(OperationContext $operation, string $refundId, RefundExecution $execution, string $action): stdClass
    {
        if (! Str::isUuid($refundId)) {
            throw new InvalidArgumentException('Refund identity must be a UUID.');
        }
        $refundId = strtolower($refundId);
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['refund_id' => $refundId, 'execution' => $execution->json()->object()]));

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($refundId, $execution, $action, $ids, $input) {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $row = $db->table('refunds')->where('id', $refundId)->first();
            if ($row === null) {
                throw new ApplicationError('refund_not_found');
            }
            $booking = $this->context->lock($scope, $row->booking_id);
            $this->access->admin($db, $scope->operation->actor);
            // Booking serializes all S2 decisions. Trigger acquires protected Payment before modifying Refund.
            $row = $db->table('refunds')->where('id', $refundId)->first();
            $target = new SourceReference(SourceType::Refund, $refundId);
            $replay = $this->evidence->replay($scope, SourceType::Refund, $refundId, $action, $input);
            if ($replay !== null) {
                return $replay;
            }
            $authorization = $db->table('audit_logs')->where('entity_type', 'Refund')->where('entity_id', $refundId)->where('action', 'refund.source')->first();
            if ($authorization === null) {
                throw new ApplicationError('refund_authorization_requires_review');
            }
            $original = json_decode($authorization->after_values, false, 512, JSON_THROW_ON_ERROR)->intent;
            if ($original->payment_id !== $row->payment_id || $original->participant_id !== $row->participant_id
                || $original->confirmed_cash_refund_amount !== $row->confirmed_cash_refund_amount) {
                throw new ApplicationError('refund_authorization_requires_review');
            }
            $this->cancellation($scope, $booking, $row->participant_id, $original->cancellation_audit_id, CarbonImmutable::parse($row->confirmed_at), false);
            $now = $scope->operation->clock->now()->utc();
            if ($execution->executedAt !== null && ($execution->executedAt > $now || $execution->executedAt < CarbonImmutable::parse($row->confirmed_at))) {
                throw new ApplicationError('invalid_execution_chronology');
            }
            $values = [
                'actual_cash_refund_amount' => $execution->amount ?? $row->actual_cash_refund_amount,
                'execution_reference' => $execution->source->reference ?? $row->execution_reference,
                'executed_at' => $execution->executedAt?->utc()->format('Y-m-d H:i:s.uP') ?? ($row->executed_at === null ? null : CarbonImmutable::parse($row->executed_at)->utc()->format('Y-m-d H:i:s.uP')),
            ];
            $review = null;
            foreach ($values as $field => $value) {
                $old = $field === 'executed_at' && $row->{$field} !== null ? CarbonImmutable::parse($row->{$field})->utc()->format('Y-m-d H:i:s.uP') : $row->{$field};
                if ($old !== null && $old !== $value) {
                    $review = 'immutable_execution_evidence';
                }
            }
            $status = $execution->status->value;
            if ($values['actual_cash_refund_amount'] !== null && $values['actual_cash_refund_amount'] !== $row->confirmed_cash_refund_amount) {
                $status = 'NeedsReview';
            }
            if ($row->status === 'Succeeded' && $status !== 'Succeeded') {
                $review = 'successful_execution_immutable';
            }
            $actual = BigDecimal::of($values['actual_cash_refund_amount'] ?? '0.00');
            $consumed = $status === 'Succeeded' ? $actual : BigDecimal::max($actual, $row->confirmed_cash_refund_amount);
            $payment = $db->table('payments')->where('id', $row->payment_id)->first();
            if ($this->records->consumed($scope, $row->payment_id, $row->id)->plus($consumed)->isGreaterThan($payment->amount_received)) {
                $review = 'execution_exceeds_receipt';
            }
            if ($review !== null) {
                // Keep contradictory supplied evidence in audit; never overwrite the authoritative row or release its reservation.
                return $this->records->finish($scope, $ids, $target, $action, $input,
                    $this->result($row, 'NeedsReview', $review), $execution->evidence, $booking->booker_customer_id);
            }
            if ($execution->source !== null) {
                if ($db->table('refunds')->where('execution_reference', $execution->source->reference)->where('id', '<>', $row->id)->exists()) {
                    throw new ApplicationError('execution_identity_conflict');
                }
                $this->records->claimExecution($scope, $execution->source, $row->id);
            }
            $values['status'] = $status;
            $values['failure_information'] = in_array($status, ['Failed', 'NeedsReview'], true) ? $execution->evidence : null;
            $changed = $row->status !== $status || $row->actual_cash_refund_amount !== $values['actual_cash_refund_amount']
                || $row->execution_reference !== $values['execution_reference'] || $row->failure_information !== $values['failure_information']
                || ($row->executed_at === null && $values['executed_at'] !== null);
            if ($changed) {
                $before = new JsonObject((object) array_intersect_key(get_object_vars($row), $values));
                $db->table('refunds')->where('id', $row->id)->update($values);
                $this->records->transition($scope, $ids, $target, $before, new JsonObject((object) $values), $execution->evidence);
            }
            $row = $db->table('refunds')->where('id', $row->id)->first();

            return $this->records->finish($scope, $ids, $target, $action, $input, $this->result($row, $status), $execution->evidence, $booking->booker_customer_id, $changed);
        });
    }

    private function result(stdClass $row, string $outcome, ?string $reason = null): stdClass
    {
        return (object) ['id' => $row->id, 'outcome' => $outcome, 'reason' => $reason, 'status' => $row->status,
            'actual_cash_refund_amount' => $row->actual_cash_refund_amount, 'execution_reference' => $row->execution_reference,
            'executed_at' => $row->executed_at === null ? null : CarbonImmutable::parse($row->executed_at)->utc()->format('Y-m-d H:i:s.uP')];
    }

    private function cancellation(TransactionScope $scope, stdClass $booking, string $participantId, string $auditId,
        CarbonImmutable $authorizedAt, bool $newDecision): void
    {
        $db = $scope->connection;
        $participant = $db->table('booking_participants')->where('id', $participantId)->where('booking_id', $booking->id)->first();
        $departure = $db->table('departures')->where('id', $booking->departure_id)->first();
        $audit = $db->table('audit_logs')->where('id', $auditId)->first();
        if ($participant === null) {
            throw new ApplicationError('refund_ownership_conflict');
        }
        if ($audit === null || $audit->actor_kind !== 'Operator' || $audit->performed_by === null
            || ! in_array($audit->action, ['cancel', 'booking.cancelled', 'participant.cancelled'], true)
            || ! (($audit->entity_type === 'BookingParticipant' && $audit->entity_id === $participantId)
                || ($audit->entity_type === 'Booking' && $audit->entity_id === $booking->id))) {
            throw new ApplicationError('cancellation_evidence_requires_review');
        }
        $after = $audit->after_values === null ? null : json_decode($audit->after_values, false, 512, JSON_THROW_ON_ERROR);
        $cancelled = $audit->entity_type === 'Booking' ? ($after->status ?? null) : ($after->travel_status ?? null);
        $performed = CarbonImmutable::parse($audit->performed_at);
        if ($cancelled !== 'Cancelled' || $performed > $authorizedAt || $departure->starts_at === null
            || $authorizedAt >= CarbonImmutable::parse($departure->starts_at)
            || ($newDecision && ($participant->travel_status !== 'Cancelled' || $booking->status === 'Completed'
                || in_array($departure->status, ['InProgress', 'Completed'], true)))) {
            throw new ApplicationError('ordinary_refund_not_authorized');
        }
    }
}
