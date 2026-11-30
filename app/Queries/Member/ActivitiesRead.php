<?php

namespace App\Queries\Member;

use App\Data\Member\ActivitySummary;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ActivitiesRead
{
    private function scoped(string $customer): Builder
    {
        return DB::table('vip_activities as a')->leftJoin('vip_activity_registrations as r', function (JoinClause $join) use ($customer) {
            $join->on('r.activity_id', '=', 'a.id')->where('r.customer_id', $customer);
        })->where(fn (Builder $q) => $q->where('a.publication_status', 'Published')->orWhereNotNull('r.id'))
            ->select('a.id', 'a.title', 'a.description', 'a.location', 'a.starts_at', 'a.ends_at', 'a.publication_status',
                'r.registration_status', 'r.confirmed_at', 'r.membership_level_snapshot', 'a.capacity')
            ->selectSub(DB::table('vip_activity_registrations as occupied')->whereColumn('occupied.activity_id', 'a.id')
                ->where('occupied.registration_status', 'Confirmed')->selectRaw('count(*)'), 'confirmed_count');
    }

    /** @return array<string, mixed> */
    public function page(string $customer, string $group, CarbonImmutable $at, int $size, int $page): array
    {
        $query = $this->scoped($customer);
        if ($group === 'upcoming') {
            $query->where('a.publication_status', 'Published')->where(function (Builder $q) use ($at): void {
                $q->where('a.ends_at', '>=', $at->toIso8601String())->orWhere(fn (Builder $b) => $b->whereNull('a.ends_at')->where('a.starts_at', '>=', $at->toIso8601String()));
            });
        } else {
            $query->whereNotNull('r.id');
        }
        $rows = $query->orderBy('a.starts_at', $group === 'upcoming' ? 'asc' : 'desc')->orderBy('a.id')->paginate($size, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn (stdClass $r) => (new ActivitySummary($r, $at))->toArray())->all(),
            'pagination' => ReadPage::metadata($rows, '/member/activities', ['group' => $group])];
    }

    public function detail(string $customer, string $activity, ?CarbonImmutable $at = null): ActivitySummary
    {
        $row = $this->scoped($customer)->where('a.id', $activity)->first();
        abort_if($row === null, 404);

        return new ActivitySummary($row, $at ?? CarbonImmutable::now());
    }
}
