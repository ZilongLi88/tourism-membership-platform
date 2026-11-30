<?php

namespace App\Data\Member;

final readonly class SunBalance
{
    public function __construct(public string $balance) {}

    /** @return array{balance: string} */
    public function toArray(): array
    {
        return ['balance' => $this->balance];
    }
}
