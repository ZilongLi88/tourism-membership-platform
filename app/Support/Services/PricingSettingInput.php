<?php

namespace App\Support\Services;

use App\Services\SettingsService;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/** New policy submissions only; historical storage/calculation parsers retain their precision. */
final class PricingSettingInput
{
    public static function vip(mixed $value): string
    {
        self::precision($value, 1);

        return SettingsService::vipPercentage($value);
    }

    public static function sun(mixed $value): string
    {
        self::precision($value, 2);
        $canonical = ExactNumbers::sunValue($value);
        if (BigDecimal::of($canonical)->isLessThan('0.01') || BigDecimal::of($canonical)->isGreaterThan('10.00')) {
            throw new InvalidArgumentException('Sun unit value must be between 0.01 and 10.00.');
        }

        return $canonical;
    }

    private static function precision(mixed $value, int $scale): void
    {
        if (! is_string($value) || ! preg_match('/\A\d+(?:\.\d{1,'.$scale.'})?\z/D', $value)) {
            throw new InvalidArgumentException('Exact decimal input exceeds permitted precision.');
        }
    }
}
