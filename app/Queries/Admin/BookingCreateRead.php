<?php

namespace App\Queries\Admin;

use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Presentation\AucklandDates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Bounded selection projections, not identity resolution or price authority. */
final class BookingCreateRead
{
    /** @param array<string,mixed> $filters
     * @return array<string,mixed> */
    public function customers(array $filters, int $page): array
    {
        $query = DB::table('customers')->select('id', 'display_name', 'phone', 'date_of_birth', 'registered_at', 'member_status');
        if (! empty($filters['name'])) {
            $query->whereRaw('normalize(btrim(display_name), NFC) COLLATE "C" = ? COLLATE "C"', [IdentityName::normalize($filters['name'])]);
        }
        if (! empty($filters['phone'])) {
            $query->where('phone', PhoneNumber::parse($filters['phone'])->e164);
        }
        if (! empty($filters['date_of_birth'])) {
            $query->where('date_of_birth', $filters['date_of_birth']);
        }
        $rows = $query->orderBy('display_name')->orderBy('id')->paginate(10, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => ['id' => $r->id, 'name' => $r->display_name, 'phone' => $r->phone,
            'date_of_birth' => $r->date_of_birth, 'registered' => $r->registered_at !== null, 'status' => $r->member_status])->all(),
            'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()];
    }

    /** @return array<string,mixed> */
    public function departures(int $page, CarbonImmutable $at): array
    {
        $seats = DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->whereIn('b.status', ['Pending', 'Confirmed'])->where('p.travel_status', 'Booked')
            ->select('b.departure_id')->selectRaw('count(*) as reserved')->groupBy('b.departure_id');
        $rows = DB::table('departures as d')->join('tours as t', 't.id', '=', 'd.tour_id')->leftJoinSub($seats, 's', 's.departure_id', '=', 'd.id')
            ->where('d.status', 'Published')->where('d.starts_at', '>', $at)->whereRaw('d.capacity > coalesce(s.reserved,0)')
            ->select('d.id', 't.title', 'd.starts_at', 'd.ends_at', 'd.status', 'd.capacity', 's.reserved', 'd.tour_fee_amount', 'd.ticket_fee_amount', 'd.boat_ferry_amount')
            ->orderBy('d.starts_at')->orderBy('d.id')->paginate(10, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'starts_at' => AucklandDates::instant($r->starts_at),
            'ends_at' => AucklandDates::instant($r->ends_at), 'status' => $r->status, 'capacity' => (int) $r->capacity, 'reserved' => (int) $r->reserved,
            'available' => (int) $r->capacity - (int) $r->reserved, 'tour_fee' => $r->tour_fee_amount, 'ticket' => $r->ticket_fee_amount, 'boat' => $r->boat_ferry_amount])->all(),
            'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()];
    }
}
