<?php

namespace App\Support\Services;

use RuntimeException;

final class ApplicationError extends RuntimeException
{
    public function __construct(public readonly string $reasonCode)
    {
        parent::__construct($reasonCode);
    }
}
