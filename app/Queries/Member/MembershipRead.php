<?php

namespace App\Queries\Member;

use App\Data\Member\MembershipSummary;
use App\Services\MembershipService;
use App\Support\Membership\GrantEvidence;
use App\Support\Membership\MembershipEvidence;
use App\Support\Services\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Collects authoritative evidence; all qualification decisions stay in MembershipService. */
final readonly class MembershipRead
{
    public function __construct(private MembershipService $membership) {}

    public function forCustomer(string $customer, CarbonImmutable $at): MembershipSummary
    {
        $date = BusinessDate::fromInstant($at);
        $lower = $date->rollingLowerBoundary()->value;
        $dates = DB::table('travel_day_facts')->where('customer_id', $customer)->where('validity_status', 'Valid')
            ->where('travel_date', '>', $lower)->where('travel_date', '<=', $date->value)->pluck('travel_date')->all();
        $bonus = DB::table('referral_bonus_days')->where('beneficiary_customer_id', $customer)->where('validity_status', 'Valid')
            ->where('effective_date', '>', $lower)->where('effective_date', '<=', $date->value)->pluck('effective_date')->all();
        $grants = DB::table('manual_vip_grants')->where('customer_id', $customer)
            ->select('id', 'granted_at', 'effective_from', 'expires_at', 'revoked_at')
            ->selectRaw('CASE WHEN revoked_at IS NOT NULL THEN daily_membership.manual_vip_withdrawal_date(id) END AS withdrawal_date')
            ->get()->map(fn (stdClass $g) => new GrantEvidence($g->id, CarbonImmutable::parse($g->granted_at),
                CarbonImmutable::parse($g->effective_from), CarbonImmutable::parse($g->expires_at),
                $g->revoked_at === null ? null : CarbonImmutable::parse($g->revoked_at),
                $g->withdrawal_date === null ? null : BusinessDate::parse($g->withdrawal_date)))->all();
        $status = DB::table('customers')->where('id', $customer)->value('member_status');

        return new MembershipSummary($this->membership->evaluateAt(new MembershipEvidence($dates, $bonus, $grants), $at), $status);
    }
}
