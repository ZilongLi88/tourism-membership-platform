<?php

namespace App\Queries\Admin;

use App\Data\Member\MembershipSummary;
use App\Services\MembershipService;
use App\Support\Membership\GrantEvidence;
use App\Support\Membership\MembershipEvidence;
use App\Support\Services\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class MembershipProjection
{
    public function __construct(private MembershipService $service) {}

    /**
     * @param array<string, ?string> $customers
     * @return array<string, array<string, mixed>> */
    public function summaries(array $customers, CarbonImmutable $at): array
    {
        if ($customers === []) {
            return [];
        }
        $ids = array_keys($customers);
        $date = BusinessDate::fromInstant($at);
        $lower = $date->rollingLowerBoundary()->value;
        $travel = DB::table('travel_day_facts')->whereIn('customer_id', $ids)->where('validity_status', 'Valid')->where('travel_date', '>', $lower)->where('travel_date', '<=', $date->value)->get(['customer_id', 'travel_date'])->groupBy('customer_id');
        $bonus = DB::table('referral_bonus_days')->whereIn('beneficiary_customer_id', $ids)->where('validity_status', 'Valid')->where('effective_date', '>', $lower)->where('effective_date', '<=', $date->value)->get(['beneficiary_customer_id', 'effective_date'])->groupBy('beneficiary_customer_id');
        $grants = DB::table('manual_vip_grants')->whereIn('customer_id', $ids)->where('effective_from', '<', $date->midnightUtc()->addDay())->where('expires_at', '>', $date->midnightUtc())->select('id', 'customer_id', 'granted_at', 'effective_from', 'expires_at', 'revoked_at')->selectRaw('CASE WHEN revoked_at IS NOT NULL THEN daily_membership.manual_vip_withdrawal_date(id) END AS withdrawal_date')->get()->groupBy('customer_id');
        $result = [];
        foreach ($customers as $id => $status) {
            $evidence = [];
            foreach ($grants->get($id, collect()) as $g) {
                $evidence[] = new GrantEvidence($g->id, CarbonImmutable::parse($g->granted_at), CarbonImmutable::parse($g->effective_from), CarbonImmutable::parse($g->expires_at), $g->revoked_at === null ? null : CarbonImmutable::parse($g->revoked_at), $g->withdrawal_date === null ? null : BusinessDate::parse($g->withdrawal_date));
            }
            $result[$id] = (new MembershipSummary($this->service->evaluateAt(new MembershipEvidence($travel->get($id, collect())->pluck('travel_date')->all(), $bonus->get($id, collect())->pluck('effective_date')->all(), $evidence), $at), $status))->toArray();
        }

        return $result;
    }
}
