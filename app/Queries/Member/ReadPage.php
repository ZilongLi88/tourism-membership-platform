<?php

namespace App\Queries\Member;

use Illuminate\Pagination\LengthAwarePaginator;
use stdClass;

final class ReadPage
{
    /**
     * @param  LengthAwarePaginator<int, stdClass>  $rows
     * @param  array<string, string>  $filters
     * @return array<string, mixed>
     */
    public static function metadata(LengthAwarePaginator $rows, string $path, array $filters = []): array
    {
        $url = static fn (int $page): string => $path.'?'.http_build_query([...$filters, 'per_page' => $rows->perPage(), 'page' => $page]);

        return ['page' => $rows->currentPage(), 'total' => $rows->total(), 'last_page' => $rows->lastPage(),
            'previous' => $rows->currentPage() > 1 ? $url($rows->currentPage() - 1) : null,
            'next' => $rows->hasMorePages() ? $url($rows->currentPage() + 1) : null];
    }
}
