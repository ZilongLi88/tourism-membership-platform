<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Services\SettingsService;
use App\Support\Membership\GrantEvidence;
use App\Support\Presentation\AucklandDates;
use App\Support\Services\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class MembershipAdminRead
{
    public function __construct(private CustomersRead $customers, private MembershipProjection $membership, private SettingsService $settings) {}

    /** @return array<string,mixed> */
    public function membership(string $customer, CarbonImmutable $at, int $page): array
    {
        $identity = $this->customers->identity($customer);
        $grants = DB::table('manual_vip_grants')->where('customer_id', $customer)
            ->select('id', 'granted_at', 'effective_from', 'expires_at', 'revoked_at', 'reason')
            ->selectRaw('CASE WHEN revoked_at IS NOT NULL THEN daily_membership.manual_vip_withdrawal_date(id) END AS withdrawal_date')
            ->orderByDesc('granted_at')->orderBy('id')->paginate(20, ['*'], 'page', $page);

        return ['customer' => $identity, 'membership' => $this->membership->summaries([$customer => $identity['member_status']], $at)[$customer],
            'today' => BusinessDate::fromInstant($at)->value, 'can_first_grant' => $grants->total() === 0,
            'grants' => ['items' => $grants->getCollection()->map(fn (stdClass $g) => $this->grant($g, $at))->all(),
                'pagination' => ReadPage::metadata($grants, '/admin/customers/'.$customer.'/membership/manage')]];
    }

    /** @return array<string,mixed> */
    private function grant(stdClass $g, CarbonImmutable $at): array
    {
        $e = new GrantEvidence($g->id, CarbonImmutable::parse($g->granted_at), CarbonImmutable::parse($g->effective_from), CarbonImmutable::parse($g->expires_at),
            $g->revoked_at === null ? null : CarbonImmutable::parse($g->revoked_at), $g->withdrawal_date === null ? null : BusinessDate::parse($g->withdrawal_date));
        // Let the existing date authority determine protection; do not copy its rule into React.
        $candidate = BusinessDate::parse(max(BusinessDate::fromInstant($e->authorizedAt)->value, BusinessDate::fromInstant($e->startsAt)->value));
        $next = BusinessDate::fromInstant($candidate->midnightUtc()->setTimezone('Pacific/Auckland')->addDay());
        $protected = $e->coversDate($candidate) ? $candidate->value : ($e->coversDate($next) ? $next->value : null);

        return ['id' => $g->id, 'authorized_at' => AucklandDates::instant($g->granted_at), 'stored_start' => BusinessDate::fromInstant($e->startsAt)->value,
            'protected_from' => $protected, 'exclusive_expiry' => BusinessDate::fromInstant($e->expiresAt)->value, 'withdrawal_date' => $g->withdrawal_date,
            'covers_today' => $e->coversDate(BusinessDate::fromInstant($at)), 'expired' => $e->expiresAt->lessThanOrEqualTo($at), 'reason' => $g->reason];
    }

    /** @return array<string,mixed> */
    public function settings(CarbonImmutable $at, int $page): array
    {
        $versions = DB::table('system_settings')->where('setting_key', 'sun_nzd_value')->select('id', 'value', 'version', 'effective_from', 'changed_at', 'reason')
            ->orderByDesc('version')->paginate(20, ['*'], 'page', $page);
        $current = DB::table('system_settings')->where('setting_key', 'sun_nzd_value')->where('effective_from', '<=', $at->utc()->format('Y-m-d H:i:s.uP'))->exists()
            ? $this->settings->effectiveSunValue($at) : null;

        return ['setting_key' => 'sun_nzd_value', 'current' => $current === null ? null : ['value' => $current->getAttribute('value'), 'version' => $current->getAttribute('version'), 'effective_from' => AucklandDates::instant($current->getRawOriginal('effective_from'))],
            'versions' => ['items' => $versions->getCollection()->map(fn (stdClass $v) => ['id' => $v->id, 'value' => $v->value, 'version' => (int) $v->version, 'effective_from' => AucklandDates::instant($v->effective_from), 'changed_at' => AucklandDates::instant($v->changed_at), 'reason' => $v->reason])->all(),
                'pagination' => ReadPage::metadata($versions, '/admin/settings')]];
    }

    /** @return array<string,mixed> */
    public function vipSettings(CarbonImmutable $at, int $page): array
    {
        $query = DB::table('system_settings as s')->join('operators as o', 'o.id', '=', 's.changed_by')
            ->where('s.setting_key', SettingsService::VIP_KEY)
            ->select('s.id', 's.value', 's.version', 's.effective_from', 's.changed_at', 's.reason', 'o.display_name as operator_name');
        $project = static fn (stdClass $v): array => ['id' => $v->id, 'value' => $v->value, 'version' => (int) $v->version,
            'effective_from' => AucklandDates::instant($v->effective_from), 'changed_at' => AucklandDates::instant($v->changed_at),
            'reason' => $v->reason, 'operator_name' => $v->operator_name];
        $current = (clone $query)->where('s.effective_from', '<=', $at->utc()->format('Y-m-d H:i:s.uP'))->orderByDesc('s.effective_from')->first();
        $rows = $query->orderByDesc('s.version')->paginate(20, ['*'], 'vip_page', $page);

        return ['current' => $current === null ? null : $project($current), 'has_versions' => $rows->total() > 0,
            'versions' => ['items' => $rows->getCollection()->map($project)->all(), 'pagination' => [
                'page' => $rows->currentPage(), 'total' => $rows->total(), 'last_page' => $rows->lastPage(),
                'previous' => $page > 1 ? '/admin/settings?vip_page='.($page - 1) : null,
                'next' => $rows->hasMorePages() ? '/admin/settings?vip_page='.($page + 1) : null,
            ]]];
    }

    /** @return array<string,mixed> */
    public function fact(string $customer, string $fact): array
    {
        $row = DB::table('travel_day_facts')->where('customer_id', $customer)->where('id', $fact)->first(['id', 'travel_date', 'participant_id', 'validity_status', 'source_type', 'source_reference', 'evidence_note']);
        abort_if($row === null, 404);

        return ['id' => $row->id, 'travel_date' => $row->travel_date, 'participant_id' => $row->participant_id, 'validity_status' => $row->validity_status, 'source_type' => $row->source_type, 'source_reference' => $row->source_reference, 'evidence' => $row->evidence_note,
            'corrections' => $this->corrections($fact)];
    }

    /** @return list<array<string,mixed>> */
    private function corrections(string $fact): array
    {
        // Only this scoped service event. Never expose authentication audit payloads or raw JSON.
        return DB::table('audit_logs')->where('entity_type', 'TravelDayFact')->where('entity_id', $fact)->where('action', 'history.fact-correction')
            ->orderByDesc('performed_at')->orderBy('id')->limit(20)->get(['performed_at', 'reason', 'before_values', 'after_values'])->map(function (stdClass $a): array {
                $before = json_decode($a->before_values, true, 512, JSON_THROW_ON_ERROR);
                $after = json_decode($a->after_values, true, 512, JSON_THROW_ON_ERROR);
                $fields = array_flip(['travel_date', 'participant_id', 'validity_status']);
                $impacts = $after['review_impacts'] ?? [];
                $counts = [];
                foreach (['referral_event_ids', 'ledger_ids', 'bonus_ids', 'membership_history_ids', 'first_evidence_customer_ids', 'participant_completion_review_ids'] as $key) {
                    $counts[$key] = count($impacts[$key] ?? []);
                }

                return ['at' => AucklandDates::instant($a->performed_at), 'reason' => $a->reason, 'before' => (object) array_intersect_key($before, $fields), 'after' => (object) array_intersect_key($after, $fields),
                    'requires_review' => (bool) ($impacts['requires_review'] ?? false), 'impact_counts' => $counts];
            })->all();
    }
}
