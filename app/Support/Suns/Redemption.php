<?php

declare(strict_types=1);

namespace App\Support\Suns;

use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class Redemption
{
    /** @var array<string, int> Participant UUID => explicit whole Suns */
    public array $allocations;

    public int $quantity;

    /** @param array<string, mixed> $allocations */
    public function __construct(public string $bookingId, public string $ownerId, public string $sourceIdentity, array $allocations, public ?string $authorityReference)
    {
        if (! Str::isUuid($bookingId) || ! Str::isUuid($ownerId) || trim($sourceIdentity) === '' || strlen($sourceIdentity) > 512 || $allocations === []) {
            throw new InvalidArgumentException('Explicit booking, owner, source and allocations are required.');
        }
        $values = [];
        foreach ($allocations as $participant => $amount) {
            if (! Str::isUuid($participant) || isset($values[strtolower($participant)])) {
                throw new InvalidArgumentException('Allocation participants must be distinct UUIDs.');
            }
            $quantity = ExactNumbers::suns($amount);
            if ($quantity <= 0) {
                throw new InvalidArgumentException('Allocation quantities must be positive.');
            }
            $values[strtolower($participant)] = $quantity;
        }
        ksort($values);
        $this->allocations = $values;
        $this->quantity = ExactNumbers::suns(ExactNumbers::sumSuns(array_values($values)));
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['booking_id' => strtolower($this->bookingId), 'owner_id' => strtolower($this->ownerId),
            'source_identity' => $this->sourceIdentity, 'allocations' => (object) $this->allocations, 'authority_reference' => $this->authorityReference]);
    }
}
