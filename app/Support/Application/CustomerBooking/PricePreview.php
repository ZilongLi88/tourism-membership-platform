<?php

namespace App\Support\Application\CustomerBooking;

use App\Services\SettingsService;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Bookings\BookingMembershipContext;
use App\Support\Bookings\BookingPricing;
use App\Support\Bookings\BookingRecords;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\GuestIdentityConflict;
use App\Support\Bookings\PricingReviewFingerprint;
use App\Support\Services\ApplicationError;
use App\Support\Services\ExactNumbers;
use App\Support\Services\OperationContext;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\Transactions;

/** Customer/Guest orchestration only. Shared BookingPricing owns every traveler calculation. */
final readonly class PricePreview
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private SettingsService $settings,
        private BookingPricing $pricing, private BookingRecords $records, private GuestIdentityConflict $conflicts, private ServiceAccess $access) {}

    /** @return array<string,mixed> */
    public function calculate(OperationContext $op, BookingRequest $c): array
    {
        return (new Transactions($this->evidence->db))->run($op, function ($scope) use ($c): array {
            $db = $scope->connection;
            if ($scope->operation->actor->initiatingAccountId !== null) {
                $this->access->customer($db, $scope->operation->actor, $c->booker->id);
            } elseif ($c->guestSessionDigest === null || ! $c->booker->newGuest) {
                throw new ApplicationError('forbidden');
            }
            $identities = [];
            foreach ([$c->booker, ...array_map(fn ($p) => $p->traveler, $c->participants)] as $i) {
                $identities[$i->id] = $i;
            }
            $this->locks->operation($scope, 'customer.booking.preview', array_map(fn ($i) => 'identity:'.$i->id, array_values($identities)));
            $this->settings->lockVipDiscount($scope);
            $new = array_filter($identities, fn ($i) => $i->newGuest);
            $names = array_values(array_map(fn ($i) => $i->name, $new));
            $this->conflicts->lock($scope, $names);
            if ($this->conflicts->conflicts($db, $names) !== []) {
                throw new ApplicationError('identity_requires_review');
            }
            $this->locks->customers($scope, array_keys(array_filter($identities, fn ($i) => ! $i->newGuest)));
            $rows = $db->table('customers')->whereIn('id', array_keys($identities))->get(['id', 'display_name', 'phone'])->keyBy('id');
            foreach ($identities as $i) {
                $r = $rows->get($i->id);
                if ($i->newGuest ? $r !== null : ($r === null || IdentityName::normalize($r->display_name) !== $i->name || ($r->phone === null ? null : PhoneNumber::parse($r->phone)->e164) !== $i->phone)) {
                    throw new ApplicationError('identity_requires_review');
                }
            }
            $scope->enterLockStage(3);
            $departure = $db->table('departures')->where('id', $c->departureId)->lockForUpdate()->first() ?? throw new ApplicationError('departure_not_found');
            $this->records->beforeStart($scope, $departure);
            if ($departure->status !== 'Published' || $departure->capacity === null || $departure->capacity <= 0) {
                throw new ApplicationError('departure_not_bookable');
            }
            $reserved = $this->records->occupied($scope, $departure->id);
            if ($reserved + count($c->participants) > $departure->capacity) {
                throw new ApplicationError('departure_full');
            }
            $membershipContext = $c->calculated ? BookingMembershipContext::forBooking($scope, $c) : null;
            $prices = $cache = $items = [];
            $at = $scope->operation->clock->now();
            foreach ($c->participants as $p) {
                $price = $cache[$p->traveler->newGuest ? 'new-guest' : $p->traveler->id] ??= $this->pricing->capture($scope, $departure, $p->traveler->id, $at, $membershipContext);
                $prices[$p->id] = (object) $price;
                $items[] = ['name' => $p->traveler->name, 'membership' => $price['pricing_membership_status'], 'tour_fee' => $price['tour_fee_amount'],
                    'vip_rate' => $price['vip_discount_rate_snapshot'], 'discount' => $price['vip_discount_amount_snapshot'],
                    'net_tour_fee' => ExactNumbers::sumMoney([$price['tour_fee_amount'], '-'.$price['vip_discount_amount_snapshot']]),
                    'ticket' => $price['ticket_fee_amount'], 'boat' => $price['boat_ferry_amount'], 'final' => $price['cash_amount']];
            }

            return ['participants' => $items, 'total' => ExactNumbers::sumMoney(array_column($items, 'final')), 'available' => (int) $departure->capacity - $reserved,
                'after_booking' => (int) $departure->capacity - $reserved - count($items), 'reviewedPricingFingerprint' => PricingReviewFingerprint::from($c, $prices)];
        });
    }
}
