<?php

namespace App\Support\Bookings;

use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Server-established approved quote; this value object supplies no pricing or spending policy. */
final readonly class ParticipantQuote
{
    public string $id;

    public string $tourFee;

    public string $ticketFee;

    public string $cash;

    public string $sunDiscount;

    public int $suns;

    public function __construct(string $id, public BookingIdentity $traveler, mixed $tourFee, mixed $ticketFee,
        mixed $cash, public string $quoteReference, mixed $suns = 0, mixed $sunDiscount = '0.00')
    {
        if (! Str::isUuid($id) || trim($quoteReference) === '' || ExactNumbers::suns($suns) < 0) {
            throw new InvalidArgumentException('Explicit Participant and approved quote are required.');
        }
        $this->id = strtolower($id);
        $this->suns = ExactNumbers::suns($suns);
        $this->tourFee = ExactNumbers::money($tourFee);
        $this->ticketFee = ExactNumbers::money($ticketFee);
        $this->cash = ExactNumbers::money($cash);
        $this->sunDiscount = ExactNumbers::money($sunDiscount);
        foreach ([$this->tourFee, $this->ticketFee, $this->cash, $this->sunDiscount] as $amount) {
            if (BigDecimal::of($amount)->isNegative()) {
                throw new InvalidArgumentException('Quote values cannot be negative.');
            }
        }
        if (BigDecimal::of($this->sunDiscount)->isGreaterThan($this->tourFee)) {
            throw new InvalidArgumentException('Only Tour Fee can be offset.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['id' => $this->id, 'traveler' => $this->traveler->json()->object(),
            'tour_fee_amount' => $this->tourFee, 'ticket_fee_amount' => $this->ticketFee, 'cash_amount' => $this->cash,
            'suns_used_total' => $this->suns, 'sun_discount_amount_total' => $this->sunDiscount, 'quote_reference' => $this->quoteReference]);
    }
}
