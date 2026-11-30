<?php

namespace App\Support\Bookings;

use App\Services\SettingsService;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use InvalidArgumentException;
use stdClass;

/** Change detection over server-calculated facts, never identity or price authority. */
final class PricingReviewFingerprint
{
    /**
     * Preview and final capture use this same constructor with server pricing output.
     * Participant order is significant; object-property insertion order is not.
     *
     * @param  array<string,stdClass>  $prices  keyed by stable Participant UUID
     */
    public static function from(BookingRequest $command, array $prices): string
    {
        if (! $command->calculated || count($prices) !== count($command->participants)) {
            throw new InvalidArgumentException('A complete calculated pricing set is required.');
        }
        $participants = [];
        foreach ($command->participants as $participant) {
            $p = $prices[$participant->id] ?? throw new InvalidArgumentException('Missing calculated Participant price.');
            $participants[] = (object) [
                'participant_id' => $participant->id, 'customer_id' => $participant->traveler->id,
                'new_guest' => $participant->traveler->newGuest,
                'tour_fee' => ExactNumbers::money($p->tour_fee_amount),
                'ticket' => ExactNumbers::money($p->ticket_fee_amount),
                'boat_ferry' => ExactNumbers::money($p->boat_ferry_amount),
                'membership' => $p->pricing_membership_status,
                'vip_rate' => SettingsService::vipPercentage($p->vip_discount_rate_snapshot),
                // Immutable setting row UUID identifies the version, including Normal's zero-rate basis.
                'setting_version_id' => $p->vip_discount_setting_id,
                'vip_discount' => ExactNumbers::money($p->vip_discount_amount_snapshot),
                'cash' => ExactNumbers::money($p->cash_amount),
            ];
        }
        $canonical = new JsonObject((object) ['rule' => 'global-vip-v1', 'currency' => 'NZD',
            'booking_id' => $command->id, 'departure_id' => $command->departureId,
            'booker_id' => $command->booker->id, 'participants' => $participants]);

        return 'pricing-review-v1:'.hash('sha256', $canonical->json);
    }
}
