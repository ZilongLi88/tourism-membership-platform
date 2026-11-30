<?php

namespace App\Support\Membership;

use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;

/** Qualification evidence only; no permission to use a benefit. */
final readonly class MembershipDecision
{
    public function __construct(public CarbonImmutable $at, public BusinessDate $date, public BusinessDate $lower,
        public int $actualDays, public int $bonusDays, public string $rollingLevel, public string $level, public ?string $grantId) {}

    public function json(): JsonObject
    {
        return new JsonObject((object) [
            'evaluated_at' => $this->at->utc()->format('Y-m-d H:i:s.uP'), 'evaluated_on' => $this->date->value,
            'window_start_date' => $this->lower->value, 'window_end_date' => $this->date->value,
            'actual_travel_days' => $this->actualDays, 'referral_bonus_days' => $this->bonusDays,
            'qualifying_days' => $this->actualDays + $this->bonusDays, 'rolling_level' => $this->rollingLevel,
            'new_level' => $this->level, 'qualification_source' => $this->grantId === null ? 'rolling' : 'manual_grant',
            'manual_grant_id' => $this->grantId,
        ]);
    }
}
