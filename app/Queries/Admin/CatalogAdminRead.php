<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Support\Presentation\AucklandDates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Explicit public-independent Admin projections. No domain writes or price calculations. */
final readonly class CatalogAdminRead
{
    /** @return array<string,mixed> */
    public function tours(int $page, CarbonImmutable $at): array
    {
        $summary = DB::table('departures')->select('tour_id')->selectRaw('count(*) as departure_count')
            ->selectRaw("count(*) FILTER (WHERE status='Published') as published_count")
            ->selectRaw("count(*) FILTER (WHERE status IN ('Draft','Published') AND starts_at > ?) as upcoming_count", [$at])
            ->selectRaw("min(starts_at) FILTER (WHERE status IN ('Draft','Published') AND starts_at > ?) as next_at", [$at])->groupBy('tour_id');
        $rows = DB::table('tours as t')->leftJoinSub($summary, 'd', 'd.tour_id', '=', 't.id')
            ->select('t.id', 't.title', 'd.departure_count', 'd.published_count', 'd.upcoming_count', 'd.next_at')
            ->orderBy('t.title')->orderBy('t.id')->paginate(20, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn (stdClass $t) => ['id' => $t->id, 'title' => $t->title,
            'departure_count' => (int) $t->departure_count, 'published_count' => (int) $t->published_count,
            'upcoming_count' => (int) $t->upcoming_count, 'next_at' => $t->next_at === null ? null : AucklandDates::instant($t->next_at)])->all(),
            'pagination' => ReadPage::metadata($rows, '/admin/tours')];
    }

    /** @return array<string,mixed> */
    public function tour(string $id): array
    {
        $row = DB::table('tours')->where('id', $id)->first(['id', 'title', 'description', 'created_at', 'updated_at']);
        abort_if($row === null, 404);

        return ['id' => $row->id, 'title' => $row->title, 'description' => $row->description,
            'created_at' => AucklandDates::instant($row->created_at), 'updated_at' => AucklandDates::instant($row->updated_at)];
    }

    private function departuresQuery(): Builder
    {
        $seats = DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->select('b.departure_id')
            ->selectRaw("count(*) FILTER (WHERE b.status IN ('Pending','Confirmed') AND p.travel_status='Booked') as reserved")
            ->selectRaw("count(*) FILTER (WHERE p.travel_status='Cancelled') as cancelled")
            ->selectRaw("count(*) FILTER (WHERE p.travel_status='Travelled') as travelled")
            ->selectRaw("count(*) FILTER (WHERE p.travel_status='NoShow') as no_show")->groupBy('b.departure_id');

        return DB::table('departures as d')->join('tours as t', 't.id', '=', 'd.tour_id')
            ->leftJoinSub($seats, 'seats', 'seats.departure_id', '=', 'd.id')
            ->select('d.id', 'd.tour_id', 't.title', 'd.status', 'd.starts_at', 'd.ends_at', 'd.start_date', 'd.end_date', 'd.capacity',
                'd.tour_fee_amount', 'd.ticket_fee_amount', 'd.boat_ferry_amount', 'd.created_at', 'd.updated_at', 'seats.reserved', 'seats.cancelled', 'seats.travelled', 'seats.no_show');
    }

    /** @return array<string,mixed> */
    public function departures(?string $tour, int $page, CarbonImmutable $at): array
    {
        $rows = $this->departuresQuery()->when($tour !== null, fn (Builder $q) => $q->where('d.tour_id', $tour))
            ->orderByRaw("CASE WHEN d.starts_at > ? AND d.status IN ('Draft','Published') THEN 0 ELSE 1 END", [$at])
            ->orderBy('d.starts_at')->orderBy('d.id')->paginate(20, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn (stdClass $d) => $this->departureDto($d, $at))->all(),
            'pagination' => ReadPage::metadata($rows, $tour === null ? '/admin/departures' : '/admin/tours/'.$tour)];
    }

    /** @return array<string,mixed> */
    public function departure(string $id, CarbonImmutable $at): array
    {
        $row = $this->departuresQuery()->where('d.id', $id)->first();
        abort_if($row === null, 404);

        return $this->departureDto($row, $at);
    }

    /** @return array<string,mixed> */
    private function departureDto(stdClass $d, CarbonImmutable $at): array
    {
        $preStart = in_array($d->status, ['Draft', 'Published'], true) && CarbonImmutable::parse($d->starts_at)->greaterThan($at);

        return ['id' => $d->id, 'tour' => ['id' => $d->tour_id, 'title' => $d->title], 'status' => $d->status,
            'starts_at' => AucklandDates::instant($d->starts_at), 'ends_at' => AucklandDates::instant($d->ends_at),
            'start_date' => $d->start_date, 'end_date' => $d->end_date,
            'capacity' => ['total' => $d->capacity === null ? null : (int) $d->capacity, 'reserved' => (int) $d->reserved,
                'available' => $d->capacity === null || ! $preStart ? null : (int) $d->capacity - (int) $d->reserved,
                'review_required' => $d->capacity !== null && (int) $d->reserved > (int) $d->capacity,
                'cancelled' => (int) $d->cancelled, 'travelled' => (int) $d->travelled, 'no_show' => (int) $d->no_show],
            'catalog_prices' => ['tour_fee' => $d->tour_fee_amount, 'ticket_fee' => $d->ticket_fee_amount, 'boat_ferry' => $d->boat_ferry_amount, 'currency' => 'NZD'],
            'created_at' => AucklandDates::instant($d->created_at), 'updated_at' => AucklandDates::instant($d->updated_at),
            'can_amend' => $preStart, 'can_publish' => $preStart && $d->status === 'Draft', 'can_cancel' => $preStart];
    }
}
