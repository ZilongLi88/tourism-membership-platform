<?php

namespace App\Support\Membership;

use App\Support\Services\BusinessDate;
use Carbon\CarbonImmutable;

final readonly class GrantEvidence
{
    public function __construct(public string $id, public CarbonImmutable $authorizedAt, public CarbonImmutable $startsAt, public CarbonImmutable $expiresAt, public ?CarbonImmutable $revokedAt = null, public ?BusinessDate $withdrawalEffectiveDate = null) {}

    public function coversDate(BusinessDate $day): bool
    {
        $authorizedFrom = BusinessDate::fromInstant($this->authorizedAt)->midnightUtc()->setTimezone('Pacific/Auckland')->addDay()->format('Y-m-d');
        $withdrawal = $this->withdrawalEffectiveDate?->value;
        if ($withdrawal === null && $this->revokedAt !== null) {
            $withdrawal = BusinessDate::fromInstant($this->revokedAt)->midnightUtc()->setTimezone('Pacific/Auckland')->addDay()->format('Y-m-d');
        }

        return $day->value >= max(BusinessDate::fromInstant($this->startsAt)->value, $authorizedFrom)
            && $day->value < BusinessDate::fromInstant($this->expiresAt)->value
            && ($withdrawal === null || $day->value < $withdrawal);
    }
}
