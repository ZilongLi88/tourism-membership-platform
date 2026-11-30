<?php

namespace App\Support\Services;

use Illuminate\Database\Connection;
use LogicException;

/** One invocation's connection and context; stale scopes cannot join later transactions. */
final class TransactionScope
{
    private bool $open = true;

    private int $lockStage = 0;

    private readonly string $transactionId;

    public function __construct(public readonly Connection $connection, public readonly OperationContext $operation)
    {
        if ($connection->transactionLevel() !== 1) {
            throw new LogicException('A collaborator requires its active outer transaction.');
        }
        $this->transactionId = $connection->selectOne('SELECT pg_current_xact_id()::text AS id')->id;
        $this->assertActive();
    }

    public function assertActive(): void
    {
        if (! $this->open || $this->connection->transactionLevel() !== 1
            || $this->connection->selectOne('SELECT pg_current_xact_id()::text AS id')->id !== $this->transactionId) {
            throw new LogicException('A collaborator requires its active outer transaction.');
        }
    }

    public function enterLockStage(int $stage): void
    {
        $this->assertActive();
        if ($stage <= $this->lockStage) {
            throw new LogicException('Restart the outer transaction with the complete ordered lock set.');
        }
        $this->lockStage = $stage;
    }

    public function close(): void
    {
        $this->open = false;
    }
}
