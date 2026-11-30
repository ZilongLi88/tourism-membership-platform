<?php

namespace App\Support\Bookings;

use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Trusted completed identity resolution, never an unverified HTTP payload or fuzzy-search result. */
final readonly class BookingIdentity
{
    public string $id;

    public string $name;

    public ?string $phone;

    public function __construct(string $id, string $name, ?string $phone, public string $evidenceReference, public bool $newGuest = false)
    {
        if (! Str::isUuid($id) || trim($evidenceReference) === '') {
            throw new InvalidArgumentException('Explicit identity and completed identity evidence are required.');
        }
        $this->id = strtolower($id);
        $this->name = IdentityName::normalize($name);
        $this->phone = $phone === null ? null : PhoneNumber::parse($phone)->e164;
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['id' => $this->id, 'name' => $this->name, 'phone' => $this->phone,
            'evidence_reference' => $this->evidenceReference, 'new_guest' => $this->newGuest]);
    }
}
