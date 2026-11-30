<?php

namespace App\Data\Catalog;

final readonly class TourListItem
{
    public function __construct(public string $id, public string $title, public ?DepartureSummary $departure) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'departure' => $this->departure?->toArray()];
    }
}
