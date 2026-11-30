<?php

namespace App\Data\Catalog;

final readonly class TourDetail
{
    public function __construct(public string $id, public string $title, public ?string $description) {}

    /** @return array{id: string, title: string, description: ?string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'description' => $this->description];
    }
}
