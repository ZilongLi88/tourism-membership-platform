<?php

namespace App\Support\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** A calendar DATE, never a timestamp silently converted between zones. */
final readonly class BusinessDate
{
    private function __construct(public string $value) {}

    public static function parse(string $value): self
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Expected a finite ISO calendar date.');
        }

        return new self($value);
    }

    public static function fromInstant(DateTimeInterface $instant): self
    {
        return self::parse(CarbonImmutable::instance($instant)->setTimezone('Pacific/Auckland')->format('Y-m-d'));
    }

    public function shiftMonths(int $months): self
    {
        return self::parse($this->midnightUtc()->setTimezone('Pacific/Auckland')->addMonthsNoOverflow($months)->format('Y-m-d'));
    }

    public function rollingLowerBoundary(): self
    {
        return $this->shiftMonths(-12);
    }

    public function midnightUtc(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->value, 'Pacific/Auckland')->utc();
    }
}
