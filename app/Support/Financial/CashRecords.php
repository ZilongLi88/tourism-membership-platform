<?php

namespace App\Support\Financial;

use App\Services\NotificationService;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\TransactionScope;
use Brick\Math\BigDecimal;
use Ramsey\Uuid\Uuid;
use stdClass;

/** Shared factual evidence/financial limits; no pricing, allocation or spending policy. */
final readonly class CashRecords
{
    public function __construct(private ServiceEvidence $evidence, private AuditWriter $audit, private NotificationService $notifications) {}

    public function consumed(TransactionScope $scope, string $paymentId, ?string $except = null): BigDecimal
    {
        $query = $scope->connection->table('refunds')->where('payment_id', $paymentId);
        if ($except !== null) {
            $query->where('id', '<>', $except);
        }

        return BigDecimal::of($query->selectRaw("coalesce(sum(coalesce(actual_cash_refund_amount,0) + CASE WHEN status='Succeeded' THEN 0 ELSE greatest(confirmed_cash_refund_amount-coalesce(actual_cash_refund_amount,0),0) END),0)::text AS amount")->first()->amount);
    }

    public function sourceReplay(TransactionScope $scope, SourceType $type, string $id, string $action, JsonObject $intent): void
    {
        $row = $scope->connection->table('audit_logs')->where('entity_type', $type->value)->where('entity_id', $id)->where('action', $action)->first();
        if ($row === null) {
            throw new ApplicationError('financial_source_requires_review');
        }
        $stored = json_decode($row->after_values, false, 512, JSON_THROW_ON_ERROR);
        $intent->assertSame(new JsonObject($stored->intent));
    }

    public function establishSource(TransactionScope $scope, OperationIds $ids, SourceReference $target, string $action, JsonObject $intent): void
    {
        $this->audit->recordInTransaction($scope, $ids->for($action), $target, $action, 'Verified original financial source',
            after: new JsonObject((object) ['intent' => $intent->object()]));
    }

    public function claimExecution(TransactionScope $scope, CashSource $source, string $refundId): void
    {
        // Existing audit PK arbitrates concurrent cross-Booking claims; no new lock namespace or table.
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'tourism:refund-execution:'.$source->reference)->toString();
        $existing = $scope->connection->table('audit_logs')->where('id', $id)->first();
        $identity = new JsonObject((object) ['refund_id' => $refundId, 'source' => $source->json()->object()]);
        if ($existing !== null) {
            if ($existing->entity_type !== 'Refund' || $existing->entity_id !== $refundId || $existing->action !== 'refund.execution-source') {
                throw new ApplicationError('execution_identity_conflict');
            }
            $identity->assertSame(new JsonObject(json_decode($existing->after_values, false, 512, JSON_THROW_ON_ERROR)->identity));

            return;
        }
        try {
            $this->audit->recordInTransaction($scope, $id, new SourceReference(SourceType::Refund, $refundId), 'refund.execution-source',
                'Verified external refund identity', after: new JsonObject((object) ['identity' => $identity->object()]));
        } catch (ApplicationError $error) {
            if ($error->reasonCode !== 'idempotency_conflict') {
                throw $error;
            }
            throw new ApplicationError('execution_identity_conflict');
        }
    }

    public function transition(TransactionScope $scope, OperationIds $ids, SourceReference $target, JsonObject $before, JsonObject $after, string $reason): void
    {
        $this->audit->recordInTransaction($scope, $ids->for('refund.result-change'), $target, 'refund.result-change', $reason, $before, $after);
    }

    public function finish(TransactionScope $scope, OperationIds $ids, SourceReference $target, string $action, JsonObject $input,
        stdClass $result, string $reason, ?string $recipient, bool $notify = true): stdClass
    {
        $this->evidence->record($scope, $ids, $target, $action, $reason, $input, new JsonObject($result));
        if ($notify && $recipient !== null) {
            $this->notifications->recordInTransaction($scope, new NotificationMessage($target, $action.':'.hash('sha256', $scope->operation->operationKey),
                $recipient, $action, new JsonObject((object) ['channel' => 'in_app', 'event' => $action, 'outcome' => $result->outcome ?? 'Recorded'])));
        }

        return $result;
    }
}
