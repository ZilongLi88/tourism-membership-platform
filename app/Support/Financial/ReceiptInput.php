<?php

namespace App\Support\Financial;

use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReceiptInput
{
    public string $amount;

    public function __construct(public string $bookingId, public CashSource $source, mixed $amount,
        public CarbonImmutable $receivedAt, public string $evidence, public ?string $payerCustomerId = null, public ?string $payerDescription = null)
    {
        $this->amount = ExactNumbers::money($amount);
        if (! Str::isUuid($bookingId) || ($payerCustomerId !== null && ! Str::isUuid($payerCustomerId))
            || BigDecimal::of($this->amount)->isLessThanOrEqualTo(0) || trim($evidence) === ''
            || ($payerCustomerId === null && trim($payerDescription ?? '') === '')
            || ($payerDescription !== null && trim($payerDescription) === '')) {
            throw new InvalidArgumentException('A receipt needs a Booking, positive NZD money, payer and verified evidence.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['booking_id' => strtolower($this->bookingId), 'source' => $this->source->json()->object(),
            'amount_received' => $this->amount, 'currency' => 'NZD', 'method' => 'bank_transfer',
            'received_at' => $this->receivedAt->utc()->format('Y-m-d H:i:s.uP'), 'evidence' => $this->evidence,
            'payer_customer_id' => $this->payerCustomerId === null ? null : strtolower($this->payerCustomerId), 'payer_description' => $this->payerDescription]);
    }
}
