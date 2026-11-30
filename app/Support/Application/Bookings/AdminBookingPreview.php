<?php

namespace App\Support\Application\Bookings;

use App\Services\SettingsService;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Bookings\BookingMembershipContext;
use App\Support\Bookings\BookingPricing;
use App\Support\Bookings\BookingRecords;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\PricingReviewFingerprint;
use App\Support\Services\ApplicationError;
use App\Support\Services\ExactNumbers;
use App\Support\Services\OperationContext;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\Transactions;

/** Non-persisting preview coordinator. All individual prices come from BookingPricing. */
final readonly class AdminBookingPreview
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private SettingsService $settings,
        private BookingPricing $pricing, private BookingRecords $records, private ServiceAccess $access) {}

    /** @return array<string,mixed> */
    public function calculate(OperationContext $op, BookingRequest $command): array
    {
        return (new Transactions($this->evidence->db))->run($op, function ($scope) use ($command): array {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $identities = [];
            foreach ([$command->booker, ...array_map(fn ($p) => $p->traveler, $command->participants)] as $i) {
                if (isset($identities[$i->id])) {
                    $identities[$i->id]->json()->assertSame($i->json());
                }
                $identities[$i->id] = $i;
            }
            $this->locks->operation($scope, 'admin.booking.preview', array_map(fn ($i) => 'identity:'.$i->id, array_values($identities)));
            $this->settings->lockVipDiscount($scope);
            $existing = array_keys(array_filter($identities, fn ($i) => ! $i->newGuest));
            $this->locks->customers($scope, $existing);
            foreach ($identities as $i) {
                $r = $db->table('customers')->where('id', $i->id)->first(['display_name', 'phone']);
                if ($i->newGuest ? $r !== null : ($r === null || IdentityName::normalize($r->display_name) !== $i->name || ($r->phone === null ? null : PhoneNumber::parse($r->phone)->e164) !== $i->phone)) {
                    throw new ApplicationError('identity_requires_review');
                }
            }
            $scope->enterLockStage(3);
            $departure = $db->table('departures')->where('id', $command->departureId)->lockForUpdate()->first() ?? throw new ApplicationError('departure_not_found');
            $this->records->beforeStart($scope, $departure);
            if ($departure->status !== 'Published' || $departure->capacity === null || $departure->capacity <= 0) {
                throw new ApplicationError('departure_not_bookable');
            }
            $reserved = $this->records->occupied($scope, $departure->id);
            if ($reserved + count($command->participants) > $departure->capacity) {
                throw new ApplicationError('departure_full');
            }
            $membershipContext = $command->calculated ? BookingMembershipContext::forBooking($scope, $command) : null;
            $prices = [];
            $cache = [];
            $rows = [];
            $at = $scope->operation->clock->now();
            foreach ($command->participants as $p) {
                $price = $cache[$p->traveler->id] ??= $this->pricing->capture($scope, $departure, $p->traveler->id, $at, $membershipContext);
                $prices[$p->id] = (object) $price;
                $rows[] = ['name' => $p->traveler->name, 'membership' => $price['pricing_membership_status'], 'tour_fee' => $price['tour_fee_amount'],
                    'vip_rate' => $price['vip_discount_rate_snapshot'], 'discount' => $price['vip_discount_amount_snapshot'],
                    'net_tour_fee' => ExactNumbers::sumMoney([$price['tour_fee_amount'], '-'.$price['vip_discount_amount_snapshot']]),
                    'ticket' => $price['ticket_fee_amount'], 'boat' => $price['boat_ferry_amount'], 'final' => $price['cash_amount']];
            }

            return ['participants' => $rows, 'total' => ExactNumbers::sumMoney(array_column($rows, 'final')), 'currency' => 'NZD',
                'capacity' => ['total' => (int) $departure->capacity, 'reserved' => $reserved, 'after_booking' => (int) $departure->capacity - $reserved - count($rows)],
                'fingerprint' => PricingReviewFingerprint::from($command, $prices)];
        });
    }
}
