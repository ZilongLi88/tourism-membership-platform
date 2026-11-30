<?php

namespace App\Support\Services;

use App\Models\AuditLog;
use Illuminate\Database\Connection;
use stdClass;

/** Durable operation evidence in the existing audit model; callers hold the subject lock. */
final readonly class ServiceEvidence
{
    public function __construct(public Connection $db, private AuditWriter $audit) {}

    public function assertScope(TransactionScope $scope): void
    {
        $scope->assertActive();
        if ($scope->connection !== $this->db) {
            throw new \LogicException('Collaborators must share the owning connection.');
        }
    }

    public function input(OperationContext $operation, JsonObject $arguments): JsonObject
    {
        return new JsonObject((object) [
            'arguments' => $arguments->object(), 'command' => $operation->command->object(), 'rule_version' => $operation->ruleVersion,
            'actor' => (object) ['kind' => $operation->actor->kind->value, 'operator_id' => $operation->actor->operatorId,
                'customer_id' => $operation->actor->initiatingCustomerId, 'account_id' => $operation->actor->initiatingAccountId],
        ]);
    }

    public function replay(TransactionScope $scope, SourceType $type, ?string $targetId, string $action, JsonObject $input, ?string $operatorScope = null, ?string $customerScope = null): ?stdClass
    {
        $this->assertScope($scope);
        $query = $scope->connection->table('audit_logs')->where('entity_type', $type->value)->where('action', $action)
            ->where('operation_key', $scope->operation->operationKey);
        // Opt-in principal scope for Admin catalog commands; existing callers retain their contract.
        if ($operatorScope !== null) {
            $query->where('actor_kind', 'Operator')->where('performed_by', $operatorScope);
        }
        if ($customerScope !== null) {
            $query->where('actor_kind', 'System')->whereNull('performed_by')
                ->where('after_values->_operation->initiating_customer_id', $customerScope);
        }
        if ($targetId !== null) {
            $query->where('entity_id', $targetId);
        }
        $rows = $query->get();
        if ($rows->isEmpty()) {
            return null;
        }
        if ($rows->count() !== 1) {
            throw new ApplicationError('operation_evidence_requires_review');
        }
        $evidence = json_decode($rows->first()->after_values, false, 512, JSON_THROW_ON_ERROR);
        $input->assertSame(new JsonObject($evidence->request));

        return $evidence->result;
    }

    public function record(TransactionScope $scope, OperationIds $ids, SourceReference $target, string $action, string $reason, JsonObject $input, JsonObject $result): AuditLog
    {
        return $this->audit->recordInTransaction($scope, $ids->for($action.':receipt'), $target, $action, $reason,
            after: new JsonObject((object) ['request' => $input->object(), 'result' => $result->object()]));
    }
}
