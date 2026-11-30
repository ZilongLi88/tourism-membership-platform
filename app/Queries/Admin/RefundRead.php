<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Support\Presentation\AucklandDates;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Admin-only projections. Controllers authorize before querying; services own eligibility and limits. */
final class RefundRead
{
    /** @return array<string,mixed> */
    public function page(string $booking, int $page): array
    {
        abort_unless(DB::table('bookings')->where('id', $booking)->exists(), 404);
        $rows = $this->query($booking)->orderByDesc('r.confirmed_at')->orderByDesc('r.id')->paginate(20, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => $this->item($r))->all(),
            'pagination' => ReadPage::metadata($rows, '/admin/bookings/'.$booking.'/refunds')];
    }

    private function query(string $booking): Builder
    {
        return DB::table('refunds as r')->join('booking_participants as p', 'p.id', '=', 'r.participant_id')
            ->join('operators as o', 'o.id', '=', 'r.confirmed_by')->where('r.booking_id', $booking)
            ->select('r.id', 'r.payment_id', 'r.participant_id', 'r.confirmed_cash_refund_amount', 'r.actual_cash_refund_amount',
                'r.status', 'r.reason', 'r.confirmed_at', 'r.executed_at', 'r.execution_reference', 'r.failure_information',
                'p.participant_identity_snapshot as traveler', 'o.display_name as authorizer')
            ->selectSub(DB::table('audit_logs as latest')->where('latest.entity_type', 'Refund')->whereColumn('latest.entity_id', 'r.id')
                ->whereIn('latest.action', ['refund.execution-recorded', 'refund.reconciled'])->orderByDesc('latest.performed_at')->orderByDesc('latest.id')
                ->limit(1)->selectRaw("latest.after_values->'result'->>'outcome'"), 'latest_outcome');
    }

    /** @return array<string,mixed> */
    private function item(stdClass $r): array
    {
        $reference = json_decode($r->execution_reference ?? '', true);

        return ['id' => $r->id, 'payment_id' => $r->payment_id, 'participant_id' => $r->participant_id,
            'traveler' => $r->traveler, 'authorized' => $r->confirmed_cash_refund_amount, 'actual' => $r->actual_cash_refund_amount,
            'status' => $r->status, 'reason' => $r->reason, 'authorizer' => $r->authorizer, 'authorized_at' => AucklandDates::instant($r->confirmed_at),
            'executed_at' => $r->executed_at === null ? null : AucklandDates::instant($r->executed_at),
            'execution_instant' => $r->executed_at === null ? null : CarbonImmutable::parse($r->executed_at)->setTimezone('Pacific/Auckland')->format('Y-m-d\TH:i:s.uP'),
            'reference' => is_array($reference) && is_string($reference[1] ?? null) ? $reference[1] : $r->execution_reference,
            'review_required' => $r->status === 'NeedsReview' || $r->latest_outcome === 'NeedsReview',
            'review_note' => $r->failure_information];
    }

    /** @return array<string,mixed> */
    public function payment(string $booking, string $payment): array
    {
        $p = DB::table('payments')->where('booking_id', $booking)->where('id', $payment)->first(['id', 'amount_received', 'payer_description', 'received_at']);
        abort_if($p === null, 404);
        $consumed = DB::table('refunds')->where('payment_id', $payment)
            ->selectRaw("coalesce(sum(coalesce(actual_cash_refund_amount,0) + CASE WHEN status='Succeeded' THEN 0 ELSE greatest(confirmed_cash_refund_amount-coalesce(actual_cash_refund_amount,0),0) END),0)::text AS total")->first()->total;

        return ['id' => $p->id, 'amount' => $p->amount_received, 'payer' => $p->payer_description,
            'received_at' => AucklandDates::instant($p->received_at), 'available_source' => (string) BigDecimal::of($p->amount_received)->minus($consumed)->toScale(2)];
    }

    /** @return array<string,mixed> */
    public function participants(string $booking, string $payment, int $page): array
    {
        $rows = DB::table('booking_participants')->where('booking_id', $booking)->where('travel_status', 'Cancelled')
            ->orderBy('id')->paginate(20, ['id', 'participant_identity_snapshot', 'cash_amount'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => ['id' => $r->id, 'name' => $r->participant_identity_snapshot, 'price' => $r->cash_amount])->all(),
            'pagination' => ReadPage::metadata($rows, '/admin/bookings/'.$booking.'/payments/'.$payment.'/refunds')];
    }

    public function participant(string $booking, string $participant): stdClass
    {
        return DB::table('booking_participants')->where('booking_id', $booking)->where('id', $participant)
            ->first(['id', 'participant_identity_snapshot', 'travel_status', 'cash_amount']) ?? abort(404);
    }

    public function cancellation(string $booking, string $participant): ?string
    {
        return DB::table('audit_logs')->where('actor_kind', 'Operator')->whereNotNull('performed_by')
            ->whereIn('action', ['cancel', 'booking.cancelled', 'participant.cancelled'])
            ->where(function (Builder $q) use ($booking, $participant): void {
                $q->where(fn (Builder $b) => $b->where('entity_type', 'Booking')->where('entity_id', $booking)->where('after_values->status', 'Cancelled'))
                    ->orWhere(fn (Builder $p) => $p->where('entity_type', 'BookingParticipant')->where('entity_id', $participant)->where('after_values->travel_status', 'Cancelled'));
            })->orderBy('performed_at')->orderBy('id')->value('id');
    }

    /** @return array<string,mixed> */
    public function detail(string $booking, string $refund, int $page): array
    {
        $r = $this->query($booking)->where('r.id', $refund)->first();
        abort_if($r === null, 404);
        $rows = DB::table('audit_logs as a')->leftJoin('operators as o', 'o.id', '=', 'a.performed_by')
            ->where('a.entity_type', 'Refund')->where('a.entity_id', $refund)->whereIn('a.action', ['refund.execution-recorded', 'refund.reconciled'])
            ->orderByDesc('a.performed_at')->orderByDesc('a.id')->paginate(20, ['a.action', 'a.reason', 'a.performed_at', 'a.after_values', 'o.display_name'], 'page', $page);

        return ['refund' => $this->item($r), 'payment' => $this->payment($booking, $r->payment_id),
            'evidence' => ['items' => $rows->getCollection()->map(function ($a): array {
                $result = json_decode($a->after_values, true)['result'] ?? [];

                return ['action' => $a->action, 'operator' => $a->display_name, 'recorded_at' => AucklandDates::instant($a->performed_at),
                    'evidence' => $a->reason, 'outcome' => $result['outcome'] ?? null, 'stored_status' => $result['status'] ?? null];
            })->all(), 'pagination' => ReadPage::metadata($rows, '/admin/bookings/'.$booking.'/refunds/'.$refund)]];
    }

    public function target(string $booking, string $refund): void
    {
        abort_unless(DB::table('refunds')->where('booking_id', $booking)->where('id', $refund)->exists(), 404);
    }
}
