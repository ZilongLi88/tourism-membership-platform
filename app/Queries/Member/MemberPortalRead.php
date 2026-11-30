<?php

namespace App\Queries\Member;

use App\Data\Member\MemberDashboard;
use App\Data\Member\SunBalance;
use App\Data\Member\SunHistoryItem;
use App\Services\LittleSunService;
use App\Support\Services\ActorContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class MemberPortalRead
{
    public function __construct(private MembershipRead $membership, private TripsRead $trips, private LittleSunService $suns) {}

    public function dashboard(string $customer, ActorContext $actor, CarbonImmutable $at): MemberDashboard
    {
        [$count, $next] = $this->trips->upcoming($customer, $at->setTimezone('Pacific/Auckland')->format('Y-m-d'));
        $unread = DB::table('notifications')->where('recipient_customer_id', $customer)->where('payload->channel', 'in_app')->whereNull('read_at')->count();

        return new MemberDashboard($this->membership->forCustomer($customer, $at),
            new SunBalance($this->suns->balance($actor, $customer)), $count, $next, $unread);
    }

    /** @return array<string, mixed> */
    public function suns(string $customer, ActorContext $actor, int $size, int $page): array
    {
        $rows = DB::table('sun_transactions')->where('customer_id', $customer)->orderByDesc('posted_at')->orderByDesc('id')
            ->paginate($size, ['id', 'transaction_type', 'signed_suns', 'business_date', 'posted_at'], 'page', $page);

        return [...(new SunBalance($this->suns->balance($actor, $customer)))->toArray(),
            'items' => $rows->getCollection()->map(fn (stdClass $r) => (new SunHistoryItem($r))->toArray())->all(),
            'pagination' => ReadPage::metadata($rows, '/member/suns')];
    }
}
