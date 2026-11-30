<?php

namespace App\Data\Member;

use App\Support\Presentation\AucklandDates;
use Carbon\CarbonImmutable;
use stdClass;

final readonly class ActivitySummary
{
    public function __construct(private stdClass $row, private CarbonImmutable $at) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $r = $this->row;

        return ['id' => $r->id, 'title' => $r->title, 'description' => $r->description, 'location' => $r->location,
            'starts_at' => AucklandDates::instant($r->starts_at), 'ends_at' => $r->ends_at === null ? null : AucklandDates::instant($r->ends_at),
            'publication_status' => $r->publication_status,
            'capacity' => ['total' => (int) $r->capacity, 'confirmed' => (int) $r->confirmed_count, 'remaining' => (int) $r->capacity - (int) $r->confirmed_count],
            'accepting_registrations' => $r->publication_status === 'Published' && CarbonImmutable::parse($r->starts_at) > $this->at,
            'own_registration' => $r->registration_status === null ? null : ['status' => $r->registration_status,
                'confirmed_at' => $r->confirmed_at === null ? null : AucklandDates::instant($r->confirmed_at),
                'confirmed_membership_level' => $r->membership_level_snapshot]];
    }
}
