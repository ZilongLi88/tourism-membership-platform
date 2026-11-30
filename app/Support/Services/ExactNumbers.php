<?php

declare(strict_types=1);

namespace App\Support\Services;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/** Representation and arithmetic only; no balance, spending or reward decisions. */
final class ExactNumbers
{
    public static function suns(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^-?\d+$/D', (string) $value)) {
            throw new InvalidArgumentException('Suns must be whole integer input.');
        }
        $number = BigInteger::of($value);
        if ($number->isLessThan('-2147483648') || $number->isGreaterThan('2147483647')) {
            throw new InvalidArgumentException('Suns exceed PostgreSQL integer storage.');
        }

        return $number->toInt();
    }

    public static function money(mixed $value): string
    {
        return self::decimal($value, 14, 2);
    }

    public static function sunValue(mixed $value): string
    {
        $value = self::decimal($value, 12, 6);
        if (BigDecimal::of($value)->isLessThanOrEqualTo(0)) {
            throw new InvalidArgumentException('Sun value must be positive.');
        }

        return $value;
    }

    private static function decimal(mixed $value, int $precision, int $scale): string
    {
        if (! is_string($value) || ! preg_match('/^-?\d+(?:\.\d{1,'.$scale.'})?$/D', $value)) {
            throw new InvalidArgumentException('Expected an exact decimal string within the storage scale.');
        }
        $number = BigDecimal::of($value)->toScale($scale);
        if ($number->abs()->isGreaterThanOrEqualTo('1'.str_repeat('0', $precision - $scale))) {
            throw new InvalidArgumentException('Decimal exceeds storage precision.');
        }

        return (string) $number;
    }

    public static function allocationAmount(mixed $suns, mixed $value): string
    {
        $quantity = self::suns($suns);
        if ($quantity < 0) {
            throw new InvalidArgumentException('Allocation quantity cannot be negative.');
        }

        return self::money((string) BigDecimal::of(self::sunValue($value))->multipliedBy($quantity)->toScale(2, RoundingMode::HalfUp));
    }

    /** @param list<string> $amounts */
    public static function sumMoney(array $amounts): string
    {
        $sum = BigDecimal::of('0.00');
        foreach ($amounts as $amount) {
            $sum = $sum->plus(self::money($amount));
        }

        return (string) $sum->toScale(2);
    }

    /** @param list<int|string> $quantities */
    public static function sumSuns(array $quantities): string
    {
        $sum = BigInteger::of(0);
        foreach ($quantities as $quantity) {
            $sum = $sum->plus(self::suns($quantity));
        }

        return (string) $sum;
    }
}
