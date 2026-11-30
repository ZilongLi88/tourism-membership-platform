<?php

namespace App\Support\Travel;

use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Explicit attendance evidence, never an inferred date range or reward decision. */
final readonly class ParticipantConfirmation
{
    public string $participantId;

    /** @var list<string> */
    public array $dates;

    /** @param list<string> $dates */
    public function __construct(string $participantId, public string $attendance, array $dates,
        public string $source, public string $reason, public ?CarbonImmutable $completedAt = null)
    {
        if (! Str::isUuid($participantId) || ! in_array($attendance, ['Travelled', 'NoShow'], true)
            || trim($source) === '' || strlen($source) > 512 || trim($reason) === '') {
            throw new InvalidArgumentException('Explicit participant, attendance, source and reason are required.');
        }
        $this->participantId = strtolower($participantId);
        $normalized = array_map(static fn (string $date): string => BusinessDate::parse($date)->value, $dates);
        sort($normalized);
        if (count(array_unique($normalized)) !== count($normalized)
            || ($attendance === 'Travelled' && $normalized === [])
            || ($attendance === 'NoShow' && ($normalized !== [] || $completedAt !== null))
            || ($completedAt !== null && BusinessDate::fromInstant($completedAt)->value !== end($normalized))) {
            throw new InvalidArgumentException('Attendance requires consistent explicit qualifying dates and optional completion instant.');
        }
        $this->dates = $normalized;
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['participant_id' => $this->participantId, 'attendance' => $this->attendance,
            'dates' => $this->dates, 'source' => $this->source, 'reason' => $this->reason,
            'completed_at' => $this->completedAt?->utc()->format('Y-m-d H:i:s.uP')]);
    }
}
