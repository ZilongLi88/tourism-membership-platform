<?php

namespace App\Queries\Admin;

use App\Data\Admin\AdminCustomer;
use App\Queries\Member\ReadPage;
use App\Services\LittleSunService;
use App\Support\Services\ActorContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class CustomersRead
{
    public function __construct(private MembershipProjection $membership, private LittleSunService $suns) {}

    private function base(): Builder
    {
        return DB::table('customers as c')->leftJoin('auth_accounts as a', 'a.customer_id', '=', 'c.id')->select('c.id', 'c.display_name', 'c.phone', 'c.date_of_birth', 'c.registered_at', 'c.member_status', 'c.phone_verified_at')
            ->selectRaw('a.id IS NOT NULL AS account_exists, a.disabled_at IS NOT NULL AS account_disabled');
    }

    /**
     * @param array<string, string|int> $input
     * @return array<string, mixed> */
    public function page(array $input, CarbonImmutable $at): array
    {
        $q = $this->base();
        if (isset($input['customer_id'])) {
            $q->where('c.id', $input['customer_id']);
        }
        if (isset($input['missing'])) {
            $q->whereNull($input['missing'] === 'dob' ? 'c.date_of_birth' : 'c.phone');
        }
        if (isset($input['phone_verification'])) {
            $input['phone_verification'] === 'verified' ? $q->whereNotNull('c.phone_verified_at') : $q->whereNull('c.phone_verified_at');
        }
        foreach (['phone', 'date_of_birth'] as $field) {
            if (isset($input[$field])) {
                $q->where('c.'.$field, $input[$field]);
            }
        }
        if (isset($input['name'])) {
            $q->whereRaw('(normalize(btrim(c.display_name), NFC) COLLATE "C") = ? COLLATE "C"', [$input['name']]);
        }
        if (isset($input['status'])) {
            $q->where('c.member_status', $input['status']);
        }
        if (isset($input['registration'])) {
            $input['registration'] === 'guest' ? $q->whereNull('c.registered_at') : $q->whereNotNull('c.registered_at');
        }
        if (isset($input['account'])) {
            match ($input['account']) {
                'missing' => $q->whereNull('a.id'), 'disabled' => $q->whereNotNull('a.disabled_at'), default => $q->whereNotNull('a.id')->whereNull('a.disabled_at'),
            };
        }
        $sort = ($input['sort'] ?? 'name') === 'registered' ? 'c.registered_at' : 'c.display_name';
        $rows = $q->orderBy($sort)->orderBy('c.id')->paginate((int) ($input['per_page'] ?? 20), ['*'], 'page', (int) ($input['page'] ?? 1));
        $summaries = $this->membership->summaries($rows->getCollection()->pluck('member_status', 'id')->all(), $at);
        $filters = array_intersect_key($input, array_flip(['name', 'phone', 'date_of_birth', 'status', 'registration', 'account', 'sort', 'customer_id', 'missing', 'phone_verification']));

        return ['items' => $rows->getCollection()->map(fn (stdClass $r) => (new AdminCustomer($r, $summaries[$r->id]))->toArray())->all(),
            'pagination' => ReadPage::metadata($rows, '/admin/customers', array_map(strval(...), $filters))];
    }

    /**
     * @return array<string, mixed> */
    public function identity(string $id): array
    {
        $r = $this->base()->where('c.id', $id)->addSelect('c.email', 'c.home_address', 'c.registration_source')->first();
        abort_if($r === null, 404);

        return (new AdminCustomer($r))->toArray(true);
    }

    /**
     * @return array<string, mixed> */
    public function detail(string $id, ActorContext $actor, CarbonImmutable $at): array
    {
        $customer = $this->identity($id);
        $customer['membership'] = $this->membership->summaries([$id => $customer['member_status']], $at)[$id];
        $counts = DB::selectOne(<<<'SQL'
SELECT (SELECT count(*) FROM bookings b WHERE b.booker_customer_id=? OR EXISTS (SELECT 1 FROM booking_participants p WHERE p.booking_id=b.id AND p.customer_id=?)) AS bookings,
(SELECT count(*) FROM travel_day_facts WHERE customer_id=?) AS travel_facts,
(SELECT count(*) FROM referral_relationships WHERE referred_customer_id=?) AS referral_roots,
(SELECT count(*) FROM manual_vip_grants WHERE customer_id=?) AS manual_grants,
(SELECT coalesce(sum(p.amount_received),0.00)::text FROM payments p JOIN bookings b ON b.id=p.booking_id WHERE b.booker_customer_id=?) AS received,
(SELECT coalesce(sum(r.actual_cash_refund_amount),0.00)::text FROM refunds r JOIN bookings b ON b.id=r.booking_id WHERE b.booker_customer_id=?) AS actual_refunded
SQL, array_fill(0, 7, $id));

        return ['customer' => $customer, 'summary' => ['bookings' => (int) $counts->bookings, 'travel_facts' => (int) $counts->travel_facts, 'referral_roots' => (int) $counts->referral_roots, 'manual_grants' => (int) $counts->manual_grants,
            'suns_balance' => $this->suns->balance($actor, $id), 'booker_payments' => ['currency' => 'NZD', 'received' => $counts->received, 'actual_refunded' => $counts->actual_refunded]]];
    }
}
