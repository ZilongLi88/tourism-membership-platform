<?php

namespace App\Support\Services;

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final class AuditWriter
{
    public function recordInTransaction(
        TransactionScope $scope,
        string $id,
        SourceReference $target,
        string $action,
        string $reason,
        ?JsonObject $before = null,
        ?JsonObject $after = null,
        ?CarbonImmutable $effectiveAt = null,
        ?CarbonImmutable $performedAt = null,
    ): AuditLog {
        $target->assertExists($scope);
        if (! Str::isUuid($id) || trim($action) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('Audit identity, action and reason are required.');
        }
        $actor = $scope->operation->actor;
        $db = $scope->connection;
        if ($actor->initiatingCustomerId !== null && ! $db->table('customers')->where('id', $actor->initiatingCustomerId)->exists()) {
            throw new ApplicationError('invalid_actor_evidence');
        }
        if ($actor->initiatingAccountId !== null) {
            $account = $db->table('auth_accounts')->where('id', $actor->initiatingAccountId)->first();
            if ($account === null || ($actor->operatorId !== null && $account->operator_id !== $actor->operatorId)
                || ($actor->initiatingCustomerId !== null && $account->customer_id !== $actor->initiatingCustomerId)
                || ($actor->operatorId === null && $actor->initiatingCustomerId === null)) {
                throw new ApplicationError('invalid_actor_evidence');
            }
        }
        $evidence = $after?->object() ?? new stdClass;
        if (property_exists($evidence, '_operation')) {
            throw new InvalidArgumentException('Operation provenance is server supplied.');
        }
        $evidence->_operation = (object) [
            'rule_version' => $scope->operation->ruleVersion,
            'initiating_customer_id' => $actor->initiatingCustomerId,
            'initiating_account_id' => $actor->initiatingAccountId,
        ];
        $after = new JsonObject($evidence);
        $values = [
            'entity_type' => $target->type->value,
            'entity_id' => $target->id,
            'action' => $action,
            'reason' => $reason,
            'actor_kind' => $actor->kind->value,
            'performed_by' => $actor->operatorId,
            'operation_key' => $scope->operation->operationKey,
        ];
        $db->table('audit_logs')->insertOrIgnore($values + [
            'id' => $id,
            'before_values' => $before?->json,
            'after_values' => $after->json,
            'effective_at' => $effectiveAt?->utc()->format('Y-m-d H:i:s.uP'),
            'performed_at' => ($performedAt ?? $scope->operation->clock->now())->utc()->format('Y-m-d H:i:s.uP'),
        ]);
        $record = AuditLog::on($db->getName())->findOrFail($id);
        foreach ($values as $key => $value) {
            $stored = $key === 'actor_kind' ? $record->getAttribute('actor_kind')->value : $record->getAttribute($key);
            if ($stored !== $value) {
                throw new ApplicationError('idempotency_conflict');
            }
        }
        if ($record->getAttribute('effective_at')?->utc()->format('Y-m-d H:i:s.uP') !== $effectiveAt?->utc()->format('Y-m-d H:i:s.uP')) {
            throw new ApplicationError('idempotency_conflict');
        }
        foreach (['before_values' => $before, 'after_values' => $after] as $field => $expected) {
            $actual = $record->getAttribute($field);
            if ($actual === null || $expected === null) {
                if (($actual === null) !== ($expected === null)) {
                    throw new ApplicationError('idempotency_conflict');
                }
            } else {
                // Database-stamped correction evidence must not be accepted from application input.
                unset($actual->_schema_xact_id);
                $expected->assertSame(new JsonObject($actual));
            }
        }

        return $record;
    }
}
