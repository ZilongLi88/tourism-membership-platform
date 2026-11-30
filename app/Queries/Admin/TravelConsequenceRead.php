<?php

namespace App\Queries\Admin;

use App\Support\Presentation\AucklandDates;
use Illuminate\Support\Facades\DB;

/** Read stored dated decisions and ledger sources; never evaluate or grant benefits. */
final class TravelConsequenceRead
{
    /** @param list<string> $facts
     * @return array<string,array<string,mixed>>
     */
    public function forFacts(array $facts): array
    {
        if ($facts === []) {
            return [];
        }
        $rows = DB::table('travel_day_facts as f')
            ->leftJoin('booking_participants as p', 'p.id', '=', 'f.participant_id')
            ->leftJoin('bookings as b', 'b.id', '=', 'p.booking_id')
            ->leftJoin('departures as d', 'd.id', '=', 'b.departure_id')
            ->leftJoin('tours as t', 't.id', '=', 'd.tour_id')
            ->leftJoin('membership_history as h', function ($join) {
                $join->on('h.customer_id', '=', 'f.customer_id')->on('h.source_reference', '=', DB::raw("'own-day:' || f.id::text"))->where('h.change_type', 'daily_evaluation');
            })
            ->leftJoin('sun_transactions as s', function ($join) {
                $join->on('s.source_travel_day_fact_id', '=', 'f.id')->where('s.transaction_type', 'own_travel_reward');
            })
            ->whereIn('f.id', $facts)->get(['f.id', 'f.travel_date', 'f.validity_status', 'f.verified_at', 't.title', 'p.settlement_status', 'p.own_eligibility_outcome',
                'h.id as history_id', 'h.evaluated_on', 'h.recorded_at', 'h.new_level', 'h.rolling_level', 'h.qualification_source', 'h.actual_travel_days', 'h.qualifying_days',
                's.signed_suns', 's.business_date', 's.posted_at']);
        $historyIds = $rows->pluck('history_id')->filter()->all();
        $impacts = DB::table('audit_logs')->where('action', 'history.fact-correction')
            ->where('after_values->review_impacts->requires_review', true)
            ->where(function ($query) use ($facts, $historyIds) {
                $query->whereIn('entity_id', $facts);
                foreach ($historyIds as $id) {
                    $query->orWhereJsonContains('after_values->review_impacts->membership_history_ids', $id);
                }
            })->get(['entity_id', 'after_values->review_impacts as impacts']);
        $result = [];
        foreach ($rows as $row) {
            $review = $impacts->contains(function ($audit) use ($row) {
                $impact = json_decode($audit->impacts, true, 512, JSON_THROW_ON_ERROR);

                return $audit->entity_id === $row->id || in_array($row->history_id, $impact['membership_history_ids'] ?? [], true);
            });
            $result[$row->id] = [
                'date' => $row->travel_date, 'trip' => $row->title, 'valid_source' => $row->validity_status === 'Valid',
                'verified_at' => AucklandDates::instant($row->verified_at),
                'decision' => $row->history_id === null ? null : [
                    'date' => $row->evaluated_on, 'membership' => $row->new_level,
                    'actual_days' => (int) $row->actual_travel_days, 'qualifying_days' => (int) $row->qualifying_days,
                    'manual_vip' => $row->qualification_source === 'manual_grant',
                    // Display the stored threshold milestone, not a newly inferred VIP transition.
                    'threshold_day' => $row->rolling_level === 'VIP' && (int) $row->qualifying_days === 12,
                    'recorded_at' => AucklandDates::instant($row->recorded_at),
                ],
                'own' => $row->signed_suns === null ? null : ['amount' => (int) $row->signed_suns,
                    'date' => $row->business_date, 'posted_at' => AucklandDates::instant($row->posted_at)],
                'guest_no_reward' => $row->own_eligibility_outcome === 'Ineligible' && $row->settlement_status === 'Succeeded',
                'review' => $review || $row->settlement_status === 'NeedsReview',
            ];
        }

        return $result;
    }
}
