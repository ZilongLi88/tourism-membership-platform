<?php

namespace App\Queries\Admin;

use App\Queries\Member\ReadPage;
use App\Support\Presentation\AucklandDates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ActivityRead
{
    private function query(): Builder
    {
        return DB::table('vip_activities as a')->select('a.*')->selectSub(DB::table('vip_activity_registrations as r')
            ->whereColumn('r.activity_id', 'a.id')->where('r.registration_status', 'Confirmed')->selectRaw('count(*)'), 'confirmed_count');
    }

    /** @return array<string,mixed> */
    public function page(int $page, string $status): array
    {
        $q = $this->query();
        if ($status !== '') {
            $q->where('a.publication_status', $status);
        }
        $rows = $q->orderByDesc('a.starts_at')->orderBy('a.id')->paginate(20, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => $this->item($r))->all(), 'pagination' => ReadPage::metadata($rows, '/admin/activities', ['status' => $status])];
    }

    public function source(string $id): stdClass
    {
        return $this->query()->where('a.id', $id)->first() ?? abort(404);
    }

    /** @return array<string,mixed> */
    public function item(stdClass $r): array
    {
        return ['id' => $r->id, 'title' => $r->title, 'description' => $r->description, 'location' => $r->location, 'status' => $r->publication_status,
            'starts_at' => AucklandDates::instant($r->starts_at), 'ends_at' => $r->ends_at === null ? null : AucklandDates::instant($r->ends_at),
            'capacity' => (int) $r->capacity, 'confirmed' => (int) $r->confirmed_count, 'remaining' => (int) $r->capacity - (int) $r->confirmed_count];
    }

    /** Service's exact catalog evidence; server-only, never accepted from browser. */
    public function expected(stdClass $r): stdClass
    {
        $v = [];
        foreach (['title', 'description', 'starts_at', 'ends_at', 'location', 'capacity', 'publication_status', 'created_by'] as $f) {
            $v[$f] = in_array($f, ['starts_at', 'ends_at'], true) && $r->$f !== null ? CarbonImmutable::parse($r->$f)->utc()->format('Y-m-d H:i:s.uP') : $r->$f;
        }

        return (object) $v;
    }

    public function registration(string $activity, string $registration): stdClass
    {
        return DB::table('vip_activity_registrations')->where('activity_id', $activity)->where('id', $registration)->first() ?? abort(404);
    }

    /** @return array<string,mixed> */
    public function roster(string $activity, int $page): array
    {
        $rows = DB::table('vip_activity_registrations as r')->join('customers as c', 'c.id', '=', 'r.customer_id')->where('r.activity_id', $activity)
            ->orderByDesc('r.registered_at')->orderBy('r.id')->paginate(20, ['r.id', 'r.customer_id', 'r.registration_status', 'r.registered_at', 'r.confirmed_at', 'r.membership_level_snapshot', 'c.display_name'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => ['id' => $r->id, 'customer_id' => $r->customer_id, 'name' => $r->display_name,
            'status' => $r->registration_status, 'registered_at' => AucklandDates::instant($r->registered_at), 'confirmed_at' => $r->confirmed_at === null ? null : AucklandDates::instant($r->confirmed_at),
            'confirmed_membership' => $r->membership_level_snapshot])->all(), 'pagination' => ReadPage::metadata($rows, '/admin/activities/'.$activity)];
    }

    /** @return list<array<string,mixed>> */
    public function history(string $activity): array
    {
        return DB::table('audit_logs as a')->leftJoin('operators as o', 'o.id', '=', 'a.performed_by')
            ->where(function (Builder $q) use ($activity): void {
                $q->where(fn (Builder $b) => $b->where('a.entity_type', 'VipActivity')->where('a.entity_id', $activity))
                    ->orWhere(fn (Builder $b) => $b->where('a.entity_type', 'VipActivityRegistration')->whereIn('a.entity_id',
                        DB::table('vip_activity_registrations')->where('activity_id', $activity)->select('id')));
            })->whereIn('a.action', ['activity.created', 'activity.published', 'activity.amended', 'activity.archived', 'activity.registration-confirmed', 'activity.registration-cancelled'])
            ->orderByDesc('a.performed_at')->orderByDesc('a.id')->limit(20)->get(['a.action', 'a.performed_at', 'a.reason', 'o.display_name'])
            ->map(fn ($r) => ['action' => $r->action, 'at' => AucklandDates::instant($r->performed_at), 'reason' => $r->reason, 'operator' => $r->display_name])->all();
    }

    /** @return array<string,mixed> */
    public function customers(string $activity, string $search, int $page): array
    {
        $q = DB::table('customers')->select('id', 'display_name', 'registered_at', 'member_status');
        if ($search !== '') {
            $q->where('display_name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%');
        }
        $rows = $q->orderBy('display_name')->orderBy('id')->paginate(20, ['*'], 'page', $page);

        return ['items' => $rows->getCollection()->map(fn ($r) => ['id' => $r->id, 'name' => $r->display_name, 'registered' => $r->registered_at !== null, 'status' => $r->member_status])->all(),
            'pagination' => ReadPage::metadata($rows, '/admin/activities/'.$activity.'/customers', ['search' => $search])];
    }

    /** @return array<string,mixed> */
    public function customer(string $id, CarbonImmutable $at): array
    {
        $r = DB::table('customers')->where('id', $id)->first(['id', 'display_name', 'registered_at', 'member_status']) ?? abort(404);
        $membership = app(MembershipProjection::class)->summaries([$id => $r->member_status], $at)[$id];

        return ['id' => $id, 'name' => $r->display_name, 'registered' => $r->registered_at !== null, 'status' => $r->member_status,
            'level' => $membership['effective_level'], 'as_of_date' => $membership['as_of_date']];
    }
}
