<?php

namespace App\Data\Catalog;

use App\Support\Presentation\AucklandDates;
use stdClass;

final readonly class DepartureSummary
{
    public function __construct(private stdClass $row) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->row->id,
            'status' => 'Published',
            'start_date' => $this->row->start_date,
            'end_date' => $this->row->end_date,
            'starts_at' => AucklandDates::instant($this->row->starts_at),
            'ends_at' => AucklandDates::instant($this->row->ends_at),
            'indicative_prices' => ['kind' => 'indicative', 'currency' => 'NZD',
                'tour_fee' => $this->row->tour_fee_amount, 'ticket_fee' => $this->row->ticket_fee_amount],
        ];
    }
}
