<?php

namespace App\Support\Financial;

use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RefundAuthorization
{
    public string $amount;

    public ?string $suggestedAmount;

    public function __construct(public string $paymentId, public string $participantId, public CashSource $source,
        mixed $amount, public string $cancellationAuditId, public string $reason, public string $sourceEvidence, mixed $suggestedAmount = null)
    {
        $this->amount = ExactNumbers::money($amount);
        $this->suggestedAmount = $suggestedAmount === null ? null : ExactNumbers::money($suggestedAmount);
        if (! Str::isUuid($paymentId) || ! Str::isUuid($participantId) || ! Str::isUuid($cancellationAuditId)
            || BigDecimal::of($this->amount)->isNegative() || ($this->suggestedAmount !== null && BigDecimal::of($this->suggestedAmount)->isNegative())
            || trim($reason) === '' || trim($sourceEvidence) === '') {
            throw new InvalidArgumentException('Explicit source attribution, cancellation evidence, amount and reason are required.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['payment_id' => strtolower($this->paymentId), 'participant_id' => strtolower($this->participantId),
            'source' => $this->source->json()->object(), 'confirmed_cash_refund_amount' => $this->amount,
            'suggested_cash_refund_amount' => $this->suggestedAmount, 'cancellation_audit_id' => strtolower($this->cancellationAuditId),
            'reason' => $this->reason, 'source_evidence' => $this->sourceEvidence]);
    }
}
