<?php

namespace App\Queries\Admin;

use App\Data\Admin\OperationalInboxItem;
use App\Queries\Member\ReadPage;
use App\Support\Presentation\BookingReference;
use App\Support\Services\Clock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Category-scoped projection only. No inbox-owned state or resolution authority. */
final readonly class OperationalInboxRead
{
    public function __construct(private ReferralReviewRead $referrals, private Clock $clock) {}

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function page(array $filters): array
    {
        $category = $filters['category'] ?? 'settlement';
        if ($category !== 'refund') {
            unset($filters['booking']);
        }
        if (! in_array($category, ['history', 'recovery'], true)) {
            unset($filters['customer']);
        }
        $customer = $filters['customer'] ?? null;
        $booking = $filters['booking'] ?? null;
        $scope = null;
        if ($customer !== null) {
            $scope = DB::table('customers')->where('id', $customer)->value('display_name') ?? abort(404);
        }
        if ($booking !== null) {
            $id = DB::table('bookings')->where('id', $booking)->value('id') ?? abort(404);
            $scope = BookingReference::display($id);
        }
        $required = match ($category) {
            'refund' => 'booking', 'history', 'recovery' => 'customer', default => null
        };
        $ready = $required === null || isset($filters[$required]);
        $items = ['items' => [], 'pagination' => null];
        if ($ready) {
            $query = match ($category) {
                'settlement' => $this->settlements(),
                'referral' => $this->referralEvents(),
                'refund' => $this->refunds($booking),
                'history' => $this->history($customer),
                'recovery' => $this->recovery($customer),
                default => throw new \InvalidArgumentException('Unsupported inbox category.'),
            };
            // Wrap projected columns so filters/order are identical for every selected source.
            $query = DB::query()->fromSub($query, 'items');
            if (isset($filters['actionability'])) {
                $query->where('handling', $filters['actionability']);
            }
            $rows = $query->orderByDesc('recorded_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1));
            $items = ['items' => $rows->getCollection()->map(fn ($row) => (new OperationalInboxItem($category, $row))->toArray())->all(),
                'pagination' => ReadPage::metadata($rows, '/admin/inbox', array_map(strval(...), array_diff_key($filters, array_flip(['page', 'per_page']))))];
        }

        return ['inbox' => $items, 'filters' => (object) $filters, 'scope_label' => $scope, 'required_scope' => $ready ? null : $required,
            'referral_gate' => $this->referrals->gate(),
            'coverage' => '按类别分别分页，不是全部未解决事项的合并列表。退款需指定预订；历史更正与协助恢复需指定客户。历史证据不会因查看而消失。'];
    }

    private function settlements(): Builder
    {
        return DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->where('p.settlement_status', 'NeedsReview')->whereNotNull('p.completion_confirmed_at')
            ->selectRaw("p.id, p.participant_identity_snapshot as label, p.settlement_status as state, p.actual_completed_on::text as factual_date, p.completion_confirmed_at as recorded_at, b.departure_id as destination_id, NULL::uuid as parent_id, 'gated'::text as handling");
    }

    private function referralEvents(): Builder
    {
        return DB::table('referral_reward_events as e')->join('customers as c', 'c.id', '=', 'e.referred_customer_id_snapshot')
            ->where('e.processing_status', 'NeedsReview')
            ->selectRaw("e.id, c.display_name as label, e.processing_status as state, e.event_business_date::text as factual_date, e.eligibility_snapshot_at as recorded_at, e.id as destination_id, c.id as parent_id, 'gated'::text as handling");
    }

    private function refunds(string $booking): Builder
    {
        $latest = DB::table('audit_logs as a')->where('a.entity_type', 'Refund')->whereColumn('a.entity_id', 'r.id')
            ->whereIn('a.action', ['refund.execution-recorded', 'refund.reconciled'])->orderByDesc('a.performed_at')->orderByDesc('a.id')->limit(1)
            ->selectRaw("a.after_values->'result'->>'outcome' as outcome, a.performed_at");

        return DB::table('refunds as r')->join('bookings as b', 'b.id', '=', 'r.booking_id')->leftJoinLateral($latest, 'latest')
            ->where('r.booking_id', $booking)->where(fn ($q) => $q->where('r.status', 'NeedsReview')->orWhere('latest.outcome', 'NeedsReview'))
            ->selectRaw("r.id, b.id::text as label, r.status as state, NULL::text as factual_date, coalesce(latest.performed_at,r.confirmed_at) as recorded_at, r.id as destination_id, r.booking_id as parent_id, 'actionable'::text as handling");
    }

    private function history(string $customer): Builder
    {
        return DB::table('travel_day_facts as f')->join('audit_logs as a', fn ($j) => $j->on('a.entity_id', '=', 'f.id')->where('a.entity_type', 'TravelDayFact'))
            ->join('customers as c', 'c.id', '=', 'f.customer_id')->where('f.customer_id', $customer)
            ->where('a.action', 'history.fact-correction')->where('a.after_values->review_impacts->requires_review', true)
            ->selectRaw("a.id, c.display_name as label, 'HistoricalImpact'::text as state, a.after_values->>'travel_date' as factual_date, a.performed_at as recorded_at, f.id as destination_id, f.customer_id as parent_id, 'informational'::text as handling");
    }

    private function recovery(string $customer): Builder
    {
        $at = $this->clock->now()->toIso8601String();

        return DB::table('customer_password_reset_grants as g')->join('customers as c', 'c.id', '=', 'g.customer_id')
            ->where('g.customer_id', $customer)->where('g.source', 'admin_identity_review')
            ->selectRaw("g.id, c.display_name as label, CASE WHEN g.consumed_at IS NOT NULL THEN 'Consumed' WHEN g.invalidated_at IS NOT NULL THEN 'Invalidated' WHEN g.expires_at <= ? THEN 'Expired' ELSE 'Issued' END as state, NULL::text as factual_date, g.created_at as recorded_at, c.id as destination_id, NULL::uuid as parent_id, CASE WHEN g.consumed_at IS NULL AND g.invalidated_at IS NULL AND g.expires_at > ? THEN 'gated' ELSE 'informational' END as handling", [$at, $at]);
    }
}
