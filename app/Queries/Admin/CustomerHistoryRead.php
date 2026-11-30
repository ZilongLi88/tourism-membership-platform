<?php

namespace App\Queries\Admin;

use App\Data\Admin\AdminHistoryItem;
use App\Queries\Member\ReadPage;
use App\Services\PaymentService;
use App\Support\Services\ActorContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class CustomerHistoryRead
{
    public function __construct(private PaymentService $payments) {}

    private function bookings(string $customer): Builder
    {
        return DB::table('bookings as b')->where(fn (Builder $q) => $q->where('b.booker_customer_id', $customer)->orWhereExists(fn (Builder $p) => $p->selectRaw('1')->from('booking_participants as own')->whereColumn('own.booking_id', 'b.id')->where('own.customer_id', $customer)));
    }

    private function query(string $customer, string $section): Builder
    {
        $bookings = $this->bookings($customer)->select('b.id');

        return match ($section) {
            'trips' => $this->bookings($customer)->join('departures as d', 'd.id', '=', 'b.departure_id')->join('tours as t', 't.id', '=', 'd.tour_id')->select('b.id', 't.title', 'b.status as booking_status', 'd.status as departure_status', 'd.starts_at', 'd.ends_at')->selectRaw('b.booker_customer_id = ? AS booker', [$customer])->orderByDesc('d.starts_at')->orderBy('b.id'),
            'participants' => DB::table('booking_participants')->where('customer_id', $customer)->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('created_at')->orderBy('id'),
            'travel' => DB::table('travel_day_facts')->where('customer_id', $customer)->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('travel_date')->orderBy('id'),
            'membership' => DB::table('membership_history')->where('customer_id', $customer)->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('evaluated_on')->orderBy('id'),
            'manual-vip' => DB::table('manual_vip_grants')->where('customer_id', $customer)->select('id', 'granted_at', 'effective_from', 'expires_at', 'revoked_at', 'reason')->selectRaw('CASE WHEN revoked_at IS NOT NULL THEN daily_membership.manual_vip_withdrawal_date(id) END AS withdrawal_date')->orderByDesc('granted_at')->orderBy('id'),
            'suns' => DB::table('sun_transactions')->where('customer_id', $customer)->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('posted_at')->orderBy('id'),
            'referrals' => DB::table('referral_relationship_history as h')->join('referral_relationships as r', 'r.id', '=', 'h.relationship_id')->where(fn (Builder $q) => $q->where('r.referred_customer_id', $customer)->orWhere('h.old_referrer_customer_id', $customer)->orWhere('h.new_referrer_customer_id', $customer))->select('h.id', 'h.relationship_id', 'r.referred_customer_id', 'h.old_referrer_customer_id', 'h.new_referrer_customer_id', 'h.version', 'h.relationship_status', 'h.effective_from', 'h.changed_at')->orderByDesc('h.changed_at')->orderBy('h.id'),
            'referral-events' => DB::table('referral_reward_events')->where(fn (Builder $q) => $q->where('referrer_customer_id_snapshot', $customer)->orWhere('referred_customer_id_snapshot', $customer))->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('event_business_date')->orderBy('id'),
            'payments' => DB::table('payments')->whereIn('booking_id', $bookings)->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('received_at')->orderBy('id'),
            'refunds' => DB::table('refunds')->whereIn('booking_id', $bookings)->select(AdminHistoryItem::FIELDS[$section])->orderByDesc('confirmed_at')->orderBy('id'),
            default => abort(404),
        };
    }

    /** @return array<string, mixed> */
    public function page(string $customer, string $section, int $size, int $page): array
    {
        $rows = $this->query($customer, $section)->paginate($size, ['*'], 'page', $page);

        return ['referral_gate' => in_array($section, ['referrals', 'referral-events'], true) ? app(ReferralReviewRead::class)->gate() : null,
            'referral_reviews' => in_array($section, ['referrals', 'referral-events'], true) ? app(ReferralReviewRead::class)->records($section, $rows->getCollection()->pluck('id')->all()) : [], 'items' => $rows->getCollection()->map(fn (stdClass $r) => (new AdminHistoryItem($section, $r))->toArray())->all(),
            'pagination' => ReadPage::metadata($rows, '/admin/customers/'.$customer.'/'.$section),
            'consequences' => $section === 'travel' ? app(TravelConsequenceRead::class)->forFacts($rows->getCollection()->pluck('id')->all()) : []];
    }

    /** @return array<string, mixed> */
    public function detail(string $customer, string $section, string $record, ActorContext $actor): array
    {
        $column = match ($section) {
            'trips' => 'b.id','referrals' => 'h.id',default => 'id'
        };
        $row = $this->query($customer, $section)->where($column, $record)->first();
        abort_if($row === null, 404);
        $payment = $section === 'trips' ? $this->payments->paymentSummary($actor, $record) : null;

        return ['referral_gate' => in_array($section, ['referrals', 'referral-events'], true) ? app(ReferralReviewRead::class)->gate() : null,
            'referral_review' => in_array($section, ['referrals', 'referral-events'], true) ? (app(ReferralReviewRead::class)->records($section, [$record])[$record] ?? null) : null, 'consequence' => $section === 'travel' ? (app(TravelConsequenceRead::class)->forFacts([$record])[$record] ?? null) : null, 'record' => (new AdminHistoryItem($section, $row))->toArray(), 'payments' => $payment === null ? null : ['currency' => $payment->currency, 'received' => $payment->received, 'actual_refunded' => $payment->actual_refunded]];
    }
}
