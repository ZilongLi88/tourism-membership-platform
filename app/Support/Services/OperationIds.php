<?php

namespace App\Support\Services;

use Illuminate\Support\Str;

/** Keep one instance outside the outer transaction so retries reuse allocated IDs. */
final class OperationIds
{
    /** @var array<string, string> */
    private array $ids = [];

    public function for(string $purpose): string
    {
        return $this->ids[$purpose] ??= (string) Str::uuid();
    }
}
