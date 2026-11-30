<?php

namespace App\Queries;

use App\Support\Presentation\AucklandDates;
use App\Support\Presentation\BookingReference;
use App\Support\Services\ExactNumbers;
use Illuminate\Support\Facades\DB;

/** Receives only an owned server intent, never an HTTP Booking/Customer identifier. */
final class CustomerBookingReceipt
{
    /** @param array<string,mixed> $draft
     * @return array<string,mixed> */
    public function read(array $draft): array
    {
        $command = $draft['command'];
        $booking = DB::table('bookings as b')->join('departures as d', 'd.id', '=', 'b.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')
            ->where('b.id', $command['id'])->where('b.booker_customer_id', $command['booker']['id'])->where('b.departure_id', $command['departure_id'])
            ->first(['b.id', 'b.status', 'd.status as departure_status', 'd.starts_at', 'd.ends_at', 't.title']);
        abort_if($booking === null, 404);
        $people = DB::table('booking_participants')->where('booking_id', $booking->id)->get(['id', 'participant_identity_snapshot', 'travel_status', 'cash_amount']);
        $expected = array_column($command['participants'], 'id');
        abort_unless($people->count() === count($expected) && array_diff($expected, $people->pluck('id')->all()) === [], 404);
        $ordered = $people->keyBy('id');
        $cash = DB::table('payments')->where('booking_id', $booking->id)
            ->selectRaw('count(*) as count, coalesce(sum(amount_received),0.00)::text as received')
            ->selectSub(DB::table('refunds')->where('booking_id', $booking->id)
                ->selectRaw('coalesce(sum(actual_cash_refund_amount),0.00)::text'), 'refunded')->first();

        return ['reference' => BookingReference::display($booking->id), 'status' => $booking->status,
            'departure_status' => $booking->departure_status, 'tour' => $booking->title,
            'starts_at' => AucklandDates::instant($booking->starts_at), 'ends_at' => AucklandDates::instant($booking->ends_at),
            'booker' => $command['booker']['name'], 'booker_travels' => (bool) $draft['input']['booker_travels'],
            'travelers' => count($expected), 'people' => array_map(fn ($id) => ['name' => $ordered[$id]->participant_identity_snapshot,
                'status' => $ordered[$id]->travel_status, 'amount' => $ordered[$id]->cash_amount], $expected),
            'total' => ExactNumbers::sumMoney($people->pluck('cash_amount')->all()),
            'reserved' => $booking->status !== 'Cancelled' ? $people->where('travel_status', 'Booked')->count() : 0,
            'payment' => (int) $cash->count === 0 ? 'Unpaid' : 'Recorded',
            'cash' => ['received' => $cash->received, 'actual_refunded' => $cash->refunded],
            'trip_url' => $draft['mode'] === 'member' ? '/member/trips/'.$booking->id : null];
    }
}
