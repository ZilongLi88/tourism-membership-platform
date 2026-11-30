<?php

namespace App\Support\Membership;

final readonly class MembershipEvidence
{
    /**
     * @param  list<string>  $travelDates
     * @param  list<string>  $bonusDates
     * @param  list<GrantEvidence>  $grants
     */
    public function __construct(public array $travelDates, public array $bonusDates, public array $grants = []) {}
}
