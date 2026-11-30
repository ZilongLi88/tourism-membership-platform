<?php

namespace App\Support\Presentation;

use Carbon\CarbonImmutable;

final class AucklandDates
{
    /** @return array{iso: string, label: string} */
    public static function instant(string $value): array
    {
        $at = CarbonImmutable::parse($value)->setTimezone('Pacific/Auckland');

        return ['iso' => $at->toIso8601String(), 'label' => $at->format('Y年n月j日 H:i T')];
    }

    public static function today(): string
    {
        return CarbonImmutable::now('Pacific/Auckland')->format('Y-m-d');
    }
}
