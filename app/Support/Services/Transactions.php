<?php

namespace App\Support\Services;

use Illuminate\Database\Connection;
use LogicException;

final readonly class Transactions
{
    public function __construct(private Connection $connection) {}

    /**
     * @template T
     *
     * @param  callable(TransactionScope): T  $work
     * @return T
     */
    public function run(OperationContext $operation, callable $work): mixed
    {
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new LogicException('An outer PostgreSQL transaction must have exactly one owner.');
        }

        return $this->connection->transaction(function () use ($operation, $work) {
            $this->connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $scope = new TransactionScope($this->connection, $operation);
            try {
                $result = $work($scope);
                $scope->assertActive();

                return $result;
            } finally {
                $scope->close();
            }
        }, attempts: 3);
    }
}
