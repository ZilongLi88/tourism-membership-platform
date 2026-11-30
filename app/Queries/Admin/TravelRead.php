<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Support\Presentation\AucklandDates;
use Illuminate\Support\Facades\DB;
use stdClass;

final class TravelRead
{
    /** @return array<string,mixed> */
    public function workspace(string $departure, int $page): array
    {
        $d = DB::table('departures as d')->join('tours as t', 't.id', '=', 'd.tour_id')->where('d.id', $departure)
            ->first(['d.id', 't.title', 'd.status', 'd.starts_at', 'd.ends_at', 'd.start_date', 'd.end_date', 'd.completed_confirmed_at']);
        abort_if($d === null, 404);
        $rows = DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->where('b.departure_id', $departure)->orderBy('p.id')->paginate(20,
                ['p.id', 'p.customer_id', 'p.booking_id', 'b.status as booking_status', 'p.participant_identity_snapshot as name', 'p.travel_status',
                    'p.completion_confirmed_at', 'p.status_recorded_at', 'p.settlement_status', 'p.last_settlement_error'], 'page', $page);
        $ids = $rows->getCollection()->pluck('id')->all();
        $facts = DB::table('travel_day_facts')->whereIn('participant_id', $ids)->orderBy('travel_date')->get(['id', 'participant_id', 'travel_date', 'validity_status', 'verified_at', 'correction_reference']);
        $corrections = DB::table('audit_logs')->where('action', 'history.fact-correction')->whereIn('entity_id', $facts->pluck('id')->all())
            ->where('after_values->review_impacts->requires_review', true)->pluck('entity_id')->all();
        $referrals = DB::table('referral_relationships')->whereIn('referred_customer_id', $rows->getCollection()->pluck('customer_id')->all())->pluck('referred_customer_id')->all();

        $consequences = app(TravelConsequenceRead::class)->forFacts($facts->pluck('id')->all());

        return ['departure' => ['id' => $d->id, 'title' => $d->title, 'status' => $d->status, 'starts_at' => AucklandDates::instant($d->starts_at),
            'ends_at' => AucklandDates::instant($d->ends_at), 'start_date' => $d->start_date, 'end_date' => $d->end_date],
            'roster' => ['items' => $rows->getCollection()->map(fn (stdClass $p): array => [
                'id' => $p->id, 'booking_id' => $p->booking_id, 'customer_url' => '/admin/customers/'.$p->customer_id,
                'name' => $p->name, 'booking_status' => $p->booking_status, 'attendance' => $p->travel_status, 'settlement' => $p->settlement_status,
                'recorded_at' => AucklandDates::instant($p->status_recorded_at),
                'review' => $p->settlement_status === 'NeedsReview' || $facts->where('participant_id', $p->id)->contains(fn ($f) => in_array($f->id, $corrections, true)),
                'referral_review' => in_array($p->customer_id, $referrals, true),
                'facts' => $facts->where('participant_id', $p->id)->map(fn ($f) => ['id' => $f->id, 'date' => $f->travel_date,
                    'validity' => $f->validity_status, 'recorded_at' => AucklandDates::instant($f->verified_at), 'corrected' => $f->correction_reference !== null, 'consequence' => $consequences[$f->id] ?? null])->values()->all(),
            ])->all(), 'pagination' => ReadPage::metadata($rows, '/admin/departures/'.$departure.'/travel')]];
    }

    public function participant(string $departure, string $participant): stdClass
    {
        $p = DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->where('b.departure_id', $departure)->where('p.id', $participant)->first(['p.*']);
        abort_if($p === null, 404);

        return $p;
    }

    public function fact(string $departure, string $participant, string $fact): stdClass
    {
        $this->participant($departure, $participant);
        $f = DB::table('travel_day_facts')->where('participant_id', $participant)->where('id', $fact)->first();
        abort_if($f === null, 404);

        return $f;
    }
}
