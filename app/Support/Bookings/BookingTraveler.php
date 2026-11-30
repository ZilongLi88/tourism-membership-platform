<?php

namespace App\Support\Bookings;

use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Identity-only input for calculated pricing. No caller-supplied prices. */
final readonly class BookingTraveler
{
    public string $id;

    public function __construct(string $id, public BookingIdentity $traveler)
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Stable Participant identity required.');
        }
        $this->id = strtolower($id);
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['id' => $this->id, 'traveler' => $this->traveler->json()->object()]);
    }
}
