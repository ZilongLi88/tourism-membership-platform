<?php

namespace App\Data\Member;

use App\Support\Membership\MembershipDecision;

final readonly class MembershipSummary
{
    public function __construct(private MembershipDecision $decision, private ?string $memberStatus) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $d = $this->decision;

        return ['as_of_date' => $d->date->value, 'member_status' => $this->memberStatus,
            'effective_level' => $d->level, 'rolling_level' => $d->rollingLevel,
            'qualification_source' => $d->grantId === null ? 'rolling' : 'manual_grant',
            'actual_days' => $d->actualDays, 'bonus_days' => $d->bonusDays,
            'qualifying_days' => $d->actualDays + $d->bonusDays,
            'window_start_exclusive' => $d->lower->value, 'window_end_inclusive' => $d->date->value];
    }
}
