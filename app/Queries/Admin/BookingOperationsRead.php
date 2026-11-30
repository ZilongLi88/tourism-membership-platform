<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Services\PaymentService;
use App\Support\Presentation\AucklandDates;
use App\Support\Services\ActorContext;
use App\Support\Services\ExactNumbers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Factual operational projections; no pricing, payment classification or lifecycle writes. */
final readonly class BookingOperationsRead
{
    public function __construct(private PaymentService $payments, private CatalogAdminRead $catalog) {}

    private function query(): Builder
    {
        $places = DB::table('booking_participants')->select('booking_id')->selectRaw("count(*) AS places, count(*) FILTER (WHERE travel_status='Booked') AS booked, count(*) FILTER (WHERE travel_status='Cancelled') AS cancelled, coalesce(sum(cash_amount),0)::text AS captured_total")
            ->groupBy('booking_id');
        $receipts = DB::table('payments')->select('booking_id')->selectRaw('count(*) AS receipt_count, sum(amount_received)::text AS received')->groupBy('booking_id');

        return DB::table('bookings as b')->join('customers as c', 'c.id', '=', 'b.booker_customer_id')->join('departures as d', 'd.id', '=', 'b.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')
            ->leftJoinSub($places, 'p', 'p.booking_id', '=', 'b.id')->leftJoinSub($receipts, 'r', 'r.booking_id', '=', 'b.id')
            ->select('b.id', 'b.status', 'b.created_at', 'b.confirmed_at', 'b.cancelled_at', 'b.completed_at', 'b.booker_customer_id', 'c.display_name', 'c.registered_at', 'd.id as departure_id', 'd.status as departure_status', 'd.starts_at', 'd.tour_id', 't.title', 'p.places', 'p.booked', 'p.cancelled', 'p.captured_total', 'r.receipt_count', 'r.received');
    }

    /** @param array<string,string> $filters
     * @return array<string,mixed> */
    public function page(array $filters, int $page): array
    {
        $query = $this->query();
        foreach (['status' => 'b.status', 'booking' => 'b.id', 'booker' => 'b.booker_customer_id', 'departure' => 'b.departure_id', 'tour' => 'd.tour_id'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('d.start_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('d.start_date', '<=', $filters['to']);
        }
        $rows = $query->orderByDesc('b.created_at')->orderBy('b.id')->paginate(20, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn (stdClass $r) => $this->summary($r))->all(), 'pagination' => ReadPage::metadata($rows, '/admin/bookings', $filters)];
    }

    /** @return array<string,mixed> */
    private function summary(stdClass $r): array
    {
        return ['id' => $r->id, 'status' => $r->status, 'created_at' => AucklandDates::instant($r->created_at),
            'booker' => ['id' => $r->booker_customer_id, 'name' => $r->display_name, 'registered' => $r->registered_at !== null],
            'departure' => ['id' => $r->departure_id, 'tour_id' => $r->tour_id, 'title' => $r->title, 'status' => $r->departure_status, 'starts_at' => AucklandDates::instant($r->starts_at)],
            'places' => (int) $r->places, 'reserved' => in_array($r->status, ['Pending', 'Confirmed'], true) ? (int) $r->booked : 0, 'cancelled' => (int) $r->cancelled,
            'captured_total' => $r->captured_total ?? '0.00', 'receipts' => ['count' => (int) $r->receipt_count, 'received' => $r->received ?? '0.00']];
    }

    public function target(string $booking, ?string $participant = null): void
    {
        abort_unless(DB::table('bookings')->where('id', $booking)->exists(), 404);
        if ($participant !== null) {
            abort_unless(DB::table('booking_participants')->where('booking_id', $booking)->where('id', $participant)->exists(), 404);
        }
    }

    /** @return array<string,mixed> */
    public function detail(string $id, ActorContext $actor, CarbonImmutable $at, int $page): array
    {
        $row = $this->query()->where('b.id', $id)->first();
        abort_if($row === null, 404);
        $booking = $this->summary($row);
        $booking['completed_at'] = $row->completed_at === null ? null : AucklandDates::instant($row->completed_at);
        $booking['confirmed_at'] = $row->confirmed_at === null ? null : AucklandDates::instant($row->confirmed_at);
        $booking['cancelled_at'] = $row->cancelled_at === null ? null : AucklandDates::instant($row->cancelled_at);
        $eligible = in_array($row->departure_status, ['Draft', 'Published'], true) && CarbonImmutable::parse($row->starts_at) > $at;
        $invalid = DB::table('booking_participants')->where('booking_id', $id)->whereNotIn('travel_status', ['Booked', 'Cancelled'])->exists();
        $booking['can_confirm'] = $eligible && ! $invalid && $row->status === 'Pending';
        $booking['can_cancel'] = $eligible && ! $invalid && in_array($row->status, ['Pending', 'Confirmed'], true);
        $rows = DB::table('booking_participants as p')->leftJoin('system_settings as s', 's.id', '=', 'p.vip_discount_setting_id')
            ->where('p.booking_id', $id)->select('p.id', 'p.customer_id', 'p.participant_identity_snapshot', 'p.travel_status', 'p.status_recorded_at', 'p.tour_fee_amount', 'p.ticket_fee_amount', 'p.boat_ferry_amount', 'p.pricing_membership_status', 'p.vip_discount_rate_snapshot', 'p.vip_discount_amount_snapshot', 'p.cash_amount', 'p.currency', 'p.price_snapshot_at', 'p.sun_discount_amount_total', 's.version')
            ->orderBy('p.created_at')->orderBy('p.id')->paginate(20, ['*'], 'page', $page);
        $participants = $rows->getCollection()->map(fn (stdClass $p) => [
            'id' => $p->id, 'customer_id' => $p->customer_id, 'name' => $p->participant_identity_snapshot, 'status' => $p->travel_status,
            'status_at' => AucklandDates::instant($p->status_recorded_at), 'can_cancel' => $eligible && in_array($row->status, ['Pending', 'Confirmed'], true) && $p->travel_status === 'Booked',
            'price' => ['tour_fee' => $p->tour_fee_amount, 'ticket' => $p->ticket_fee_amount, 'boat' => $p->boat_ferry_amount, 'membership' => $p->pricing_membership_status,
                'vip_rate' => $p->vip_discount_rate_snapshot, 'vip_version' => $p->version, 'discount' => $p->vip_discount_amount_snapshot,
                'net_tour_fee' => $p->vip_discount_amount_snapshot === null ? null : ExactNumbers::sumMoney([$p->tour_fee_amount, '-'.$p->vip_discount_amount_snapshot]),
                'final' => $p->cash_amount, 'legacy_sun_discount' => $p->sun_discount_amount_total, 'currency' => $p->currency, 'captured_at' => $p->price_snapshot_at === null ? null : AucklandDates::instant($p->price_snapshot_at)]]
        )->all();
        $payment = $this->payments->paymentSummary($actor, $id);

        return ['booking' => $booking, 'participants' => ['items' => $participants, 'pagination' => ReadPage::metadata($rows, '/admin/bookings/'.$id)],
            'capacity' => $this->catalog->departure($row->departure_id, $at)['capacity'],
            'payment' => ['currency' => $payment->currency, 'receipt_count' => $payment->receipt_count, 'received' => $payment->received, 'actual_refunded' => $payment->actual_refunded,
                'reserved' => $payment->reserved, 'refund_statuses' => $payment->refund_statuses]];
    }
}
