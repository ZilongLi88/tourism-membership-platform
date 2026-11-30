<?php

namespace App\Http\Controllers\PublicCatalog;

use App\Queries\BookingEntryRead;
use App\Queries\PublicTourCatalog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class TourController
{
    public function index(Request $request, PublicTourCatalog $catalog): Response
    {
        [$period, $size, $page] = $this->filters($request);

        return Inertia::render('Public/Tours/Index', ['catalog' => $catalog->index($period, $size, $page), 'period' => $period]);
    }

    public function show(Request $request, PublicTourCatalog $catalog, string $tour): Response
    {
        [$period, $size, $page] = $this->filters($request);

        $data = $catalog->show($tour, $period, $size, $page);

        return Inertia::render('Public/Tours/Show', [...$data, 'period' => $period,
            'booking_entries' => app(BookingEntryRead::class)->entries(array_column($data['departures']['items'], 'id'))]);
    }

    /** @return array{string, int, int} */
    private function filters(Request $request): array
    {
        $data = $request->validate(['period' => ['sometimes', Rule::in(['upcoming', 'past', 'all'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return [$data['period'] ?? 'upcoming', (int) ($data['per_page'] ?? 20), (int) ($data['page'] ?? 1)];
    }
}
