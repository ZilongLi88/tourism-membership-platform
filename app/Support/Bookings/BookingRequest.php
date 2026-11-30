<?php

namespace App\Support\Bookings;

use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\JsonObject;
use App\Support\Suns\Redemption;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Server-issued booking/participant identities and verified quote/identity inputs. No public request hydration. */
final readonly class BookingRequest
{
    public string $id;

    public string $departureId;

    public bool $calculated;

    /** @param list<ParticipantQuote|BookingTraveler> $participants
     * @param list<RelationshipEvidence> $referrals */
    public function __construct(string $id, string $departureId, public BookingIdentity $booker, public array $participants,
        public ?string $guestSessionDigest = null, public ?Redemption $redemption = null, public array $referrals = [], public ?string $reviewedPricingFingerprint = null, public bool $recheckDeclaredGuests = false)
    {
        if (! Str::isUuid($id) || ! Str::isUuid($departureId) || $participants === []
            || ($guestSessionDigest !== null && ! preg_match('/^[a-f0-9]{64}$/D', $guestSessionDigest))) {
            throw new InvalidArgumentException('Booking identity, travelers and scoped session evidence are required.');
        }
        $this->calculated = $participants[0] instanceof BookingTraveler;
        foreach ($participants as $participant) {
            if (($participant instanceof BookingTraveler) !== $this->calculated) {
                throw new InvalidArgumentException('Cannot mix calculated and legacy quotes.');
            }
        }
        if ($this->calculated && ($redemption !== null || $referrals !== [])) {
            throw new InvalidArgumentException('Calculated pricing excludes redemption and referral commands.');
        }
        if ($reviewedPricingFingerprint !== null && (! $this->calculated
            || ! preg_match('/\Apricing-review-v1:[a-f0-9]{64}\z/D', $reviewedPricingFingerprint))) {
            throw new InvalidArgumentException('A valid calculated pricing review fingerprint is required.');
        }
        $this->id = strtolower($id);
        $this->departureId = strtolower($departureId);
        $ids = array_map(fn (ParticipantQuote|BookingTraveler $p) => $p->id, $participants);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Participant identities must be distinct.');
        }
        if ($redemption !== null && (strtolower($redemption->bookingId) !== $this->id || array_diff(array_keys($redemption->allocations), $ids) !== [])) {
            throw new InvalidArgumentException('Redemption must belong to this Booking and its Participants.');
        }
        $referred = [];
        foreach ($referrals as $referral) {
            if ($referral->bookingId !== $this->id || isset($referred[$referral->customerId])) {
                throw new InvalidArgumentException('Referral entry must have this booking source and one entry per traveler.');
            }
            $referred[$referral->customerId] = true;
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) (['id' => $this->id, 'departure_id' => $this->departureId, 'booker' => $this->booker->json()->object(),
            'participants' => array_map(fn (ParticipantQuote|BookingTraveler $p) => $p->json()->object(), $this->participants),
            'guest_session_digest' => $this->guestSessionDigest, 'redemption' => $this->redemption?->json()->object(),
            'referrals' => array_map(fn (RelationshipEvidence $r) => $r->json()->object(), $this->referrals)] + ($this->calculated ? ['pricing_rule' => 'global-vip-v1'] : [])
            + ($this->recheckDeclaredGuests ? ['recheck_declared_guests' => true] : [])
            + ($this->reviewedPricingFingerprint === null ? [] : ['reviewed_pricing_fingerprint' => $this->reviewedPricingFingerprint])));
    }
}
