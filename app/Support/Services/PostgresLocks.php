<?php

namespace App\Support\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Mechanisms only. Later workflows must discover their complete lock set first. */
final class PostgresLocks
{
    /** Serialize scoped operation/source identities before row locks; not a seat hold or business dedup rule.
     * @param list<string> $sources */
    public function operation(TransactionScope $scope, string $action, array $sources, bool $financial = false): void
    {
        if ($financial) {
            $this->sunValue($scope);
        } else {
            $scope->enterLockStage(1);
        }
        $actor = $scope->operation->actor;
        $principal = $actor->operatorId ?? $actor->initiatingCustomerId ?? 'trusted-guest';
        $keys = ['tourism.operation:'.$action.':'.$principal.':'.$scope->operation->operationKey];
        foreach ($sources as $source) {
            $keys[] = 'tourism.source:'.$source;
        }
        sort($keys);
        foreach (array_unique($keys) as $key) {
            $scope->connection->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }

    /** Serialize a source before it has a Customer row; always before identity locks. */
    public function enrollment(TransactionScope $scope, string $operationKey, string $intentId): void
    {
        $scope->enterLockStage(1);
        $keys = ['tourism.enrollment.operation:'.$operationKey, 'tourism.enrollment.intent:'.$intentId];
        sort($keys);
        foreach ($keys as $key) {
            $scope->connection->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }

    public function sunValue(TransactionScope $scope, bool $exclusive = false): void
    {
        $scope->enterLockStage(1);
        $function = $exclusive ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared';
        $scope->connection->select("SELECT {$function}(hashtextextended('tourism.schema.setting.sun_nzd_value', 0))");
    }

    /** @param list<string> $ids */
    public function customers(TransactionScope $scope, array $ids): void
    {
        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Customer lock identities must be UUIDs.');
            }
        }
        $scope->enterLockStage(2);
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        sort($ids);
        $found = $scope->connection->table('customers')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        if ($found !== $ids) {
            throw new ApplicationError('lock_target_not_found');
        }
    }
}
