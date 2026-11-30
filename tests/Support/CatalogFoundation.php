<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CatalogFoundation
{
    public static function tour(string $title = '海岸慢旅行'): string
    {
        $id = (string) Str::uuid();
        DB::table('tours')->insert(['id' => $id, 'title' => $title, 'description' => '轻松欣赏海岸风景。']);

        return $id;
    }

    /** @param array<string, mixed> $extra */
    public static function departure(string $tour, string $status = 'Published', string $at = '2027-01-10T09:00:00+13:00', array $extra = []): string
    {
        $id = (string) Str::uuid();
        $start = CarbonImmutable::parse($at)->setTimezone('Pacific/Auckland');
        DB::table('departures')->insert(array_replace(['id' => $id, 'tour_id' => $tour, 'status' => $status,
            'starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHours(8)->toIso8601String(), 'start_date' => $start->format('Y-m-d'),
            'end_date' => $start->addHours(8)->format('Y-m-d'), 'capacity' => 20, 'tour_fee_amount' => '120.50', 'ticket_fee_amount' => null], $extra));

        return $id;
    }
}
