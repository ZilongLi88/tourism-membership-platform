<?php

namespace App\Support\Authentication;

use InvalidArgumentException;
use Normalizer;

final class IdentityName
{
    public static function normalize(string $name): string
    {
        if (! mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 512) {
            throw new InvalidArgumentException('Invalid identity input.');
        }
        $value = Normalizer::normalize(trim($name, ' '), Normalizer::FORM_C);
        if ($value === false || $value === '') {
            throw new InvalidArgumentException('Invalid identity input.');
        }

        return $value;
    }
}
