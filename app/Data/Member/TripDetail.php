<?php

namespace App\Data\Member;

final readonly class TripDetail
{
    /**
     * @param  list<array<string, mixed>>  $prices
     * @param  array<string, string>|null  $payments
     */
    public function __construct(private TripSummary $summary, private array $prices, private ?int $participantCount, private ?array $payments, private ?string $total = null) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...$this->summary->toArray(), 'own_saved_prices' => $this->prices,
            'participant_count' => $this->participantCount, 'booking_total' => $this->total, 'payments' => $this->payments];
    }
}
