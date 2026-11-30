<?php

namespace App\Support\Financial;

use App\Support\Services\PostgresLocks;
use App\Support\Services\TransactionScope;
use stdClass;

final readonly class FinancialContext
{
    public function __construct(private PostgresLocks $locks) {}

    public function lock(TransactionScope $scope, string $bookingId, ?string $payerId = null): stdClass
    {
        $this->lockSet($scope, [$bookingId], $payerId === null ? [] : [$payerId]);

        return $scope->connection->table('bookings')->where('id', $bookingId)->first();
    }

    /**
     * @param list<string> $bookings
     * @param list<string> $owners
     * @param list<string> $roots
     * @param list<string> $sources */
    public function lockSet(TransactionScope $scope, array $bookings, array $owners, array $roots = [], ?string $action = null, array $sources = []): FinancialLockSet
    {
        return FinancialLockSet::acquire($scope, $this->locks, $bookings, $owners, $roots, $action, $sources);
    }
}
