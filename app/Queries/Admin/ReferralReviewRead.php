<?php

namespace App\Queries\Admin;

use App\Support\Presentation\AucklandDates;
use App\Support\Referrals\ReferralActivation;
use App\Support\Services\Clock;
use Illuminate\Support\Facades\DB;

/** Read-only, bounded projections of already scoped history; never grant or infer rewards. */
final readonly class ReferralReviewRead
{
    public function __construct(private ReferralActivation $activation) {}

    /** @return array<string,mixed> */
    public function gate(): array
    {
        $a = $this->activation;
        $missing = $a->enabled === null || trim($a->approvalReference ?? '') === '' || ($a->enabled && $a->date === null);

        return ['state' => $missing ? 'review' : ($a->enabled ? 'configured' : 'disabled'), 'date' => $a->date?->value];
    }

    /** @param list<string> $ids
     * @return array<string,array<string,mixed>>
     */
    public function records(string $section, array $ids): array
    {
        if ($ids === [] || ! in_array($section, ['referrals', 'referral-events'], true)) {
            return [];
        }
        if ($section === 'referrals') {
            $rows = DB::table('referral_relationship_history as h')->join('referral_relationships as r', 'r.id', '=', 'h.relationship_id')
                ->join('customers as b', 'b.id', '=', 'r.referred_customer_id')->leftJoin('customers as a', 'a.id', '=', 'h.new_referrer_customer_id')
                ->leftJoin('customers as old', 'old.id', '=', 'h.old_referrer_customer_id')->whereIn('h.id', $ids)
                ->select('b.id as customer_id', 'h.id', 'h.version', 'h.relationship_status', 'h.effective_from', 'h.changed_at', 'h.confirmed_at', 'a.display_name as inviter', 'old.display_name as previous', 'b.display_name as invitee', 'b.first_qualifying_state', 'b.first_qualifying_completed_on')
                ->selectSub(DB::table('referral_relationship_history as active')->select('active.id')->whereColumn('active.relationship_id', 'h.relationship_id')->where('active.relationship_status', 'Confirmed')->where('active.effective_from', '<=', app(Clock::class)->now())->orderByDesc('active.effective_from')->orderByDesc('active.version')->limit(1), 'current_id')
                ->selectSub(DB::table('referral_relationship_history as latest')->selectRaw('max(version)')->whereColumn('latest.relationship_id', 'h.relationship_id'), 'latest_version')->get();
            $attendance = DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')->join('departures as d', 'd.id', '=', 'b.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')
                ->whereIn('p.customer_id', $rows->pluck('customer_id')->all())->where('p.travel_status', 'Travelled')->orderByDesc('p.actual_completed_on')->orderBy('p.id')->limit(50)
                ->get(['p.customer_id', 'p.actual_completed_on', 'p.completion_confirmed_at', 'p.settlement_status', 't.title']);
            $result = [];
            foreach ($rows as $r) {
                $result[$r->id] = ['kind' => 'relationship', 'inviter' => $r->inviter, 'invitee' => $r->invitee, 'previous' => $r->previous,
                    'current' => $r->current_id === $r->id, 'version' => (int) $r->version, 'latest' => (int) $r->latest_version === (int) $r->version, 'status' => $r->relationship_status,
                    'effective' => AucklandDates::instant($r->effective_from), 'recorded' => AucklandDates::instant($r->changed_at), 'confirmed' => $r->confirmed_at === null ? null : AucklandDates::instant($r->confirmed_at),
                    'attendance' => $attendance->where('customer_id', $r->customer_id)->map(fn ($p) => ['trip' => $p->title, 'date' => $p->actual_completed_on, 'recorded' => $p->completion_confirmed_at === null ? null : AucklandDates::instant($p->completion_confirmed_at), 'status' => $p->settlement_status])->values()->all(),
                    'first_state' => $r->first_qualifying_state, 'first_date' => $r->first_qualifying_completed_on];
            }

            return $result;
        }
        $rows = DB::table('referral_reward_events as e')->join('customers as a', 'a.id', '=', 'e.referrer_customer_id_snapshot')
            ->join('customers as b', 'b.id', '=', 'e.referred_customer_id_snapshot')->join('booking_participants as p', 'p.id', '=', 'e.participant_id')
            ->join('bookings as booking', 'booking.id', '=', 'p.booking_id')->join('departures as d', 'd.id', '=', 'booking.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')
            ->leftJoin('sun_transactions as s', fn ($join) => $join->on('s.referral_reward_event_id', '=', 'e.id')->where('s.transaction_type', 'referral_travel_reward'))->whereIn('e.id', $ids)
            ->get(['e.id', 'a.display_name as inviter', 'b.display_name as invitee', 't.title', 'e.event_business_date', 'e.eligibility_snapshot_at', 'e.membership_level_snapshot', 'e.qualifying_travel_days', 'e.reward_rate', 'e.calculated_suns', 'e.eligibility_outcome', 'e.processing_status', 'e.bonus_day_outcome', 'e.is_first_qualifying_completion', 'e.settled_at', 's.signed_suns', 's.posted_at']);
        $receipts = DB::table('audit_logs')->where('action', 'like', 'referral.settled:%')->whereIn('after_values->result->id', $ids)->get(['after_values']);
        $impacts = DB::table('audit_logs')->where('action', 'history.fact-correction')->where(function ($q) use ($ids) {
            foreach ($ids as $id) {
                $q->orWhereJsonContains('after_values->review_impacts->referral_event_ids', $id);
            }
        })->get(['after_values']);
        $result = [];
        foreach ($rows as $r) {
            $receipt = null;
            foreach ($receipts as $audit) {
                $saved = json_decode($audit->after_values, true, 512, JSON_THROW_ON_ERROR)['result'];
                if (($saved['id'] ?? null) === $r->id) {
                    $receipt = $saved;
                }
            }
            $review = $impacts->contains(fn ($audit) => in_array($r->id, json_decode($audit->after_values, true, 512, JSON_THROW_ON_ERROR)['review_impacts']['referral_event_ids'] ?? [], true));
            $result[$r->id] = ['kind' => 'event', 'correction_review' => $review,
                'activation_date' => $receipt['activation_date'] ?? null,
                'date_eligible' => isset($receipt['activation_date']) ? $r->event_business_date >= $receipt['activation_date'] : null,
                'historical_enabled' => $receipt['enabled'] ?? null, 'inviter' => $r->inviter, 'invitee' => $r->invitee, 'trip' => $r->title,
                'date' => $r->event_business_date, 'snapshot_at' => AucklandDates::instant($r->eligibility_snapshot_at), 'membership' => $r->membership_level_snapshot,
                'days' => (int) $r->qualifying_travel_days, 'rate' => $r->reward_rate === null ? null : (int) $r->reward_rate,
                'calculated' => $r->calculated_suns === null ? null : (int) $r->calculated_suns, 'posted' => $r->signed_suns === null ? null : (int) $r->signed_suns,
                'posted_at' => $r->posted_at === null ? null : AucklandDates::instant($r->posted_at), 'status' => $r->processing_status, 'eligibility' => $r->eligibility_outcome,
                'bonus' => $r->bonus_day_outcome, 'first' => $r->is_first_qualifying_completion];
        }

        return $result;
    }
}
