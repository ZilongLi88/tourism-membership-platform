<?php

namespace App\Queries\Member;

use App\Data\Member\TripDetail;
use App\Data\Member\TripSummary;
use App\Services\PaymentService;
use App\Support\Services\ActorContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class TripsRead
{
    public function __construct(private PaymentService $payments) {}

    private function scoped(string $customer): Builder
    {
        return DB::table('bookings as b')->join('departures as d', 'd.id', '=', 'b.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')
            ->where(fn (Builder $q) => $q->where('b.booker_customer_id', $customer)->orWhereExists(fn (Builder $p) => $p->selectRaw('1')
                ->from('booking_participants as mine')->whereColumn('mine.booking_id', 'b.id')->where('mine.customer_id', $customer)))
            ->select('b.id', 'b.booker_customer_id', 'b.status as booking_status', 'b.created_at', 't.title', 'd.status as departure_status',
                'd.start_date', 'd.end_date', 'd.starts_at', 'd.ends_at');
    }

    private function grouped(string $customer, string $group, string $today): Builder
    {
        $q = $this->scoped($customer);
        $cancelled = "(b.status = 'Cancelled' OR d.status = 'Cancelled' OR (b.booker_customer_id <> ? AND NOT EXISTS (SELECT 1 FROM booking_participants own_active WHERE own_active.booking_id = b.id AND own_active.customer_id = ? AND own_active.travel_status <> 'Cancelled')))";
        if ($group === 'cancelled') {
            return $q->whereRaw($cancelled, [$customer, $customer]);
        }
        $q->whereRaw('NOT '.$cancelled, [$customer, $customer]);

        return $group === 'past'
            ? $q->where(fn (Builder $q) => $q->where('d.end_date', '<', $today)->orWhere('b.status', 'Completed'))
            : $q->where('d.end_date', '>=', $today)->where('b.status', '<>', 'Completed');
    }

    /**
     * @param  list<string>  $bookings
     * @return Collection<string, Collection<int, stdClass>>
     */
    private function participants(string $customer, array $bookings): Collection
    {
        return DB::table('booking_participants')->where('customer_id', $customer)->whereIn('booking_id', $bookings)
            ->orderBy('id')->get(['booking_id', 'travel_status', 'actual_completed_on'])->groupBy('booking_id');
    }

    /** @param Collection<int, stdClass> $participants */
    private function summary(stdClass $r, string $customer, Collection $participants): TripSummary
    {
        return new TripSummary($r, $r->booker_customer_id === $customer, $participants->map(fn (stdClass $p) => [
            'travel_status' => $p->travel_status, 'actual_completed_on' => $p->actual_completed_on])->all());
    }

    /** @return array<string, mixed> */
    public function page(string $customer, string $group, string $today, int $size, int $page): array
    {
        $rows = $this->grouped($customer, $group, $today)->orderBy('d.starts_at', $group === 'upcoming' ? 'asc' : 'desc')
            ->orderBy('b.id')->paginate($size, ['*'], 'page', $page);
        $own = $this->participants($customer, $rows->getCollection()->pluck('id')->all());

        return ['items' => $rows->getCollection()->map(fn (stdClass $r) => $this->summary($r, $customer, $own->get($r->id, collect()))->toArray())->all(),
            'pagination' => ReadPage::metadata($rows, '/member/trips', ['group' => $group])];
    }

    /** @return array{int, ?TripSummary} */
    public function upcoming(string $customer, string $today): array
    {
        $q = $this->grouped($customer, 'upcoming', $today);
        $count = (clone $q)->count();
        $next = $q->orderBy('d.starts_at')->orderBy('b.id')->first();

        return [$count, $next === null ? null : $this->summary($next, $customer, $this->participants($customer, [$next->id])->get($next->id, collect()))];
    }

    public function detail(string $customer, ActorContext $actor, string $booking): TripDetail
    {
        $row = $this->scoped($customer)->where('b.id', $booking)->first();
        abort_if($row === null, 404);
        $booker = $row->booker_customer_id === $customer;
        $prices = DB::table('booking_participants')->where('booking_id', $booking)->where('customer_id', $customer)->orderBy('id')
            ->get(['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount', 'vip_discount_amount_snapshot', 'cash_amount', 'suns_used_total', 'sun_discount_amount_total', 'currency', 'settlement_status'])
            ->map(fn (stdClass $p) => ['tour_fee' => $p->tour_fee_amount, 'ticket_fee' => $p->ticket_fee_amount, 'boat_fee' => $p->boat_ferry_amount, 'vip_discount' => $p->vip_discount_amount_snapshot, 'cash' => $p->cash_amount,
                'suns_used' => (string) $p->suns_used_total, 'sun_discount' => $p->sun_discount_amount_total, 'currency' => $p->currency,
                'settlement_status' => $p->settlement_status])->all();
        $totals = $booker ? DB::table('booking_participants')->where('booking_id', $booking)->selectRaw('count(*) AS count, sum(cash_amount)::text AS total')->first() : null;
        $payment = $booker ? $this->payments->paymentSummary($actor, $booking) : null;

        return new TripDetail($this->summary($row, $customer, $this->participants($customer, [$booking])->get($booking, collect())),
            $prices, $totals === null ? null : (int) $totals->count,
            $payment === null ? null : ['currency' => $payment->currency, 'received' => $payment->received, 'actual_refunded' => $payment->actual_refunded], $totals?->total);
    }
}
