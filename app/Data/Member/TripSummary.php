<?php

namespace App\Data\Member;

use App\Support\Presentation\AucklandDates;
use App\Support\Presentation\BookingReference;
use stdClass;

final readonly class TripSummary
{
    /** @param list<array<string, mixed>> $ownParticipants */
    public function __construct(private stdClass $row, private bool $booker, private array $ownParticipants) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->row->id, 'reference' => BookingReference::display($this->row->id), 'is_booker' => $this->booker, 'is_participant' => $this->ownParticipants !== [],
            'booking_status' => $this->row->booking_status, 'booked_at' => AucklandDates::instant($this->row->created_at),
            'tour_title' => $this->row->title, 'departure_status' => $this->row->departure_status,
            'start_date' => $this->row->start_date, 'end_date' => $this->row->end_date,
            'starts_at' => AucklandDates::instant($this->row->starts_at), 'ends_at' => AucklandDates::instant($this->row->ends_at),
            'own_participants' => $this->ownParticipants];
    }
}
