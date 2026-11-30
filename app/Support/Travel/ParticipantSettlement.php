<?php

namespace App\Support\Travel;

use App\Support\Referrals\FirstEvidence;
use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Identifies existing evidence; supplies neither reward rates nor eligibility overrides. */
final readonly class ParticipantSettlement
{
    public function __construct(public string $participantId, public string $completionSource, public string $reason,
        public ?string $referralHistoryId = null, public ?FirstEvidence $firstEvidence = null)
    {
        if (! Str::isUuid($participantId) || ($referralHistoryId !== null && ! Str::isUuid($referralHistoryId))
            || trim($completionSource) === '' || strlen($completionSource) > 512 || trim($reason) === '') {
            throw new InvalidArgumentException('Participant, original completion source and settlement reason are required.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['participant_id' => strtolower($this->participantId), 'completion_source' => $this->completionSource,
            'reason' => $this->reason, 'referral_history_id' => $this->referralHistoryId === null ? null : strtolower($this->referralHistoryId),
            'first_evidence' => $this->firstEvidence?->json()->object()]);
    }
}
