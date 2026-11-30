<?php

namespace App\Queries;

use App\Support\Bookings\GuestIdentityConflict;
use App\Support\Presentation\AucklandDates;
use App\Support\Services\Clock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Preliminary availability only: never reserves seats or establishes identity. */
final readonly class BookingEntryRead
{
    public function __construct(private Clock $clock) {}

    private function eligible(): Builder
    {
        return DB::table('departures as d')->where('d.status', 'Published')->where('d.starts_at', '>', $this->clock->now())->where('d.capacity', '>', 0);
    }

    /** @return array<string,mixed> */
    public function departure(string $id): array
    {
        $reserved = DB::table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->whereColumn('b.departure_id', 'd.id')->whereIn('b.status', ['Pending', 'Confirmed'])->where('p.travel_status', 'Booked')->selectRaw('count(*)');
        $d = $this->eligible()->join('tours as t', 't.id', '=', 'd.tour_id')->where('d.id', $id)
            ->select('d.id', 't.title', 'd.starts_at', 'd.ends_at', 'd.capacity')->selectSub($reserved, 'reserved')->first();
        abort_if($d === null, 404);

        return ['id' => $d->id, 'title' => $d->title, 'starts_at' => AucklandDates::instant($d->starts_at), 'ends_at' => AucklandDates::instant($d->ends_at),
            'available' => max(0, (int) $d->capacity - (int) $d->reserved)];
    }

    /** @param list<string> $ids
     * @return array<string,string> */
    public function entries(array $ids): array
    {
        return $this->eligible()->whereIn('d.id', $ids)->pluck('d.id')->mapWithKeys(fn ($id) => [$id => '/booking/departures/'.$id])->all();
    }

    /** Exact name is a review signal, never a claim; phone-only matches are deliberately not identity.
     * @param list<string> $names
     * @return list<string> */
    public function conflicts(array $names): array
    {
        return app(GuestIdentityConflict::class)->conflicts(DB::connection(), $names);
    }
}
