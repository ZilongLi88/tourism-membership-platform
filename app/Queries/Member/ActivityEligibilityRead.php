<?php

namespace App\Queries\Member;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** UI preview only. ActivityService independently rechecks admission under locks. */
final readonly class ActivityEligibilityRead
{
    public function __construct(private MembershipRead $membership) {}

    /** @return array<string,mixed> */
    public function forCustomer(string $customer, CarbonImmutable $at): array
    {
        $membership = $this->membership->forCustomer($customer, $at)->toArray();
        $registered = DB::table('customers')->where('id', $customer)->value('registered_at');

        return ['membership' => $membership, 'registered' => $registered !== null && CarbonImmutable::parse($registered) <= $at,
            'eligible' => $registered !== null && CarbonImmutable::parse($registered) <= $at && $membership['member_status'] === 'Active' && $membership['effective_level'] === 'VIP'];
    }
}
