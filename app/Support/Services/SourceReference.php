<?php

namespace App\Support\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class SourceReference
{
    public function __construct(public SourceType $type, public string $id)
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Source identity must be a UUID.');
        }
    }

    public function assertExists(TransactionScope $scope): void
    {
        $scope->assertActive();
        if (! $scope->connection->table($this->type->table())->where('id', $this->id)->exists()) {
            throw new ApplicationError('source_not_found');
        }
    }
}
