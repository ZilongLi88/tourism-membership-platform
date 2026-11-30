<?php

namespace App\Support\Application\Authentication;

final class OperatorLoginInput
{
    public static function email(mixed $value): ?string
    {
        return is_string($value) ? strtolower(trim($value)) : null;
    }
}
