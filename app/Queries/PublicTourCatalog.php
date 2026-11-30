<?php

namespace App\Queries;

use App\Data\Catalog\DepartureSummary;
use App\Data\Catalog\TourDetail;
use App\Data\Catalog\TourListItem;
use App\Support\Presentation\AucklandDates;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Public projections only: no actor, mutation service, quote or ownership data. */
final class PublicTourCatalog
{
    private const DEPARTURE_COLUMNS = ['id', 'start_date', 'end_date', 'starts_at', 'ends_at', 'tour_fee_amount', 'ticket_fee_amount'];

    private function departures(string $period, string $today): Builder
    {
        return DB::table('departures')->where('status', 'Published')
            ->when($period === 'upcoming', fn (Builder $q) => $q->where('start_date', '>=', $today))
            ->when($period === 'past', fn (Builder $q) => $q->where('start_date', '<', $today));
    }

    /** @return array<string, mixed> */
    public function index(string $period, int $perPage, int $page): array
    {
        $today = AucklandDates::today();
        $first = $this->departures($period, $today)->whereColumn('tour_id', 'tours.id')
            ->orderBy('starts_at')->orderBy('id')->limit(1)->select('id as departure_id', 'starts_at');
        $rows = DB::table('tours')->joinLateral($first, 'visible')
            ->select('tours.id', 'tours.title', 'visible.departure_id')
            ->orderBy('visible.starts_at')->orderBy('tours.id')->paginate($perPage, ['*'], 'page', $page);
        $departures = DB::table('departures')->whereIn('id', $rows->getCollection()->pluck('departure_id'))
            ->where('status', 'Published')->get(self::DEPARTURE_COLUMNS)->keyBy('id');
        $items = $rows->getCollection()->map(fn (stdClass $r) => (new TourListItem($r->id, $r->title,
            isset($departures[$r->departure_id]) ? new DepartureSummary($departures[$r->departure_id]) : null))->toArray())->all();

        return ['items' => $items, 'pagination' => $this->pagination($rows, '/tours', $period, $perPage)];
    }

    /** @return array<string, mixed> */
    public function show(string $id, string $period, int $perPage, int $page): array
    {
        // Visibility is independent of the chosen date filter: empty filtered results do not revoke publication.
        $tour = DB::table('tours')->where('id', $id)->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('departures')
            ->whereColumn('tour_id', 'tours.id')->where('status', 'Published'))->first(['id', 'title', 'description']);
        abort_if($tour === null, 404);
        $rows = $this->departures($period, AucklandDates::today())->where('tour_id', $id)
            ->orderBy('starts_at')->orderBy('id')->paginate($perPage, self::DEPARTURE_COLUMNS, 'page', $page);

        return ['tour' => (new TourDetail($tour->id, $tour->title, $tour->description))->toArray(),
            'departures' => ['items' => $rows->getCollection()->map(fn (stdClass $r) => (new DepartureSummary($r))->toArray())->all(),
                'pagination' => $this->pagination($rows, '/tours/'.$id, $period, $perPage)]];
    }

    /**
     * @param  LengthAwarePaginator<int, stdClass>  $rows
     * @return array<string, int|string|null>
     */
    private function pagination(LengthAwarePaginator $rows, string $path, string $period, int $perPage): array
    {
        $url = static fn (int $page): string => $path.'?'.http_build_query(['period' => $period, 'per_page' => $perPage, 'page' => $page]);

        return ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(),
            'previous' => $rows->currentPage() > 1 ? $url($rows->currentPage() - 1) : null,
            'next' => $rows->hasMorePages() ? $url($rows->currentPage() + 1) : null];
    }
}
