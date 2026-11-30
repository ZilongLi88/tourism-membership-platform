<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Services\PaymentService;
use App\Support\Presentation\AucklandDates;
use App\Support\Presentation\BookingReference;
use App\Support\Services\ActorContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Explicit cash projection and arithmetic comparison, never a debt ledger. */
final readonly class BookingFinancialRead
{
    public function __construct(private PaymentService $payments) {}

    /** @return array<string,mixed> */
    public function detail(string $booking, ActorContext $actor, int $page = 1): array
    {
        $facts = $this->payments->paymentSummary($actor, $booking);
        $b = DB::table('bookings as b')->join('customers as c', 'c.id', '=', 'b.booker_customer_id')
            ->join('departures as d', 'd.id', '=', 'b.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')
            ->where('b.id', $booking)->select('b.id', 'b.status', 'c.display_name', 't.title', 'd.status as departure_status')->first();
        abort_if($b === null, 404);
        $gross = BigDecimal::of(DB::table('booking_participants')->where('booking_id', $booking)
            ->selectRaw('coalesce(sum(cash_amount),0.00)::text as total')->first()->total)->toScale(2);
        $net = BigDecimal::of($facts->received)->minus($facts->actual_refunded)->toScale(2);
        $gap = $gross->minus($net);
        $rows = DB::table('payments as p')->join('operators as o', 'o.id', '=', 'p.confirmed_by')
            ->leftJoin('customers as c', 'c.id', '=', 'p.payer_customer_id')
            ->where('p.booking_id', $booking)->orderByDesc('p.received_at')->orderByDesc('p.id')
            ->select('p.id', 'p.amount_received', 'p.currency', 'p.method', 'p.receipt_reference', 'p.received_at', 'p.confirmed_at',
                'p.payer_description', 'c.display_name as payer_name', 'o.display_name as operator_name')
            ->paginate(20, ['*'], 'page', $page);

        return [
            'booking' => ['id' => $b->id, 'reference' => BookingReference::display($b->id), 'status' => $b->status,
                'booker' => $b->display_name, 'tour' => $b->title, 'departure_status' => $b->departure_status],
            'summary' => ['gross_total' => (string) $gross, 'cash_received' => $facts->received,
                'cash_refunded' => $facts->actual_refunded, 'net_cash_received' => (string) $net,
                'outstanding' => (string) ($gap->isPositive() ? $gap : BigDecimal::of('0.00')),
                'overpaid' => (string) ($gap->isNegative() ? $gap->negated() : BigDecimal::of('0.00')),
                'state' => $facts->receipt_count === 0 ? 'Unpaid' : 'Recorded',
                'quote_coverage' => $net->isGreaterThanOrEqualTo($gross) ? 'Covered' : ($net->isPositive() ? 'PartlyCovered' : 'Uncovered'),
                'receipt_count' => $facts->receipt_count, 'refund_reserved' => $facts->reserved, 'refund_statuses' => $facts->refund_statuses],
            'history' => ['items' => $rows->getCollection()->map(fn (stdClass $r): array => [
                'id' => $r->id, 'amount' => $r->amount_received, 'currency' => $r->currency, 'method' => $r->method,
                'reference' => $this->reference($r->receipt_reference),
                'payer' => $r->payer_description ?? $r->payer_name,
                'operator' => $r->operator_name, 'received_at' => AucklandDates::instant($r->received_at),
                'recorded_at' => AucklandDates::instant($r->confirmed_at),
            ])->all(), 'pagination' => ReadPage::metadata($rows, '/admin/bookings/'.$booking.'/financials')],
        ];
    }

    private function reference(?string $reference): ?string
    {
        $decoded = json_decode($reference ?? '', true);

        return is_array($decoded) && count($decoded) === 2 && is_string($decoded[1] ?? null) ? $decoded[1] : $reference;
    }
}
