<?php

namespace App\Support\Bookings;

use App\Services\MembershipService;
use App\Services\SettingsService;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\ExactNumbers;
use App\Support\Services\TransactionScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use stdClass;

/** Shared A7/A8 authority. Caller owns the transaction and Customer/Departure locks. */
final readonly class BookingPricing
{
    public function __construct(private MembershipService $membership, private SettingsService $settings) {}

    /** @return array<string,string> */
    public function capture(TransactionScope $scope, stdClass $departure, string $customer, CarbonImmutable $at, ?BookingMembershipContext $booking = null): array
    {
        $scope->assertActive();
        foreach (['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount'] as $field) {
            if ($departure->$field === null) {
                throw new ApplicationError('incomplete_departure_pricing');
            }
        }
        $decision = $booking === null
            ? $this->membership->membershipAtDate($scope, $customer, BusinessDate::fromInstant($at))
            : $this->membership->membershipForBooking($scope, $booking, $customer, BusinessDate::fromInstant($at));
        $setting = $this->settings->effectiveVipDiscount($at);
        $rate = $decision->level === 'VIP' ? SettingsService::vipPercentage($setting->value) : '0.000000';
        $tour = ExactNumbers::money($departure->tour_fee_amount);
        $ticket = ExactNumbers::money($departure->ticket_fee_amount);
        $boat = ExactNumbers::money($departure->boat_ferry_amount);
        $discount = ExactNumbers::money((string) BigDecimal::of($tour)->multipliedBy($rate)->dividedBy(100, 2, RoundingMode::HalfUp));
        $cash = ExactNumbers::money((string) BigDecimal::of($tour)->minus($discount)->plus($ticket)->plus($boat));

        return ['tour_fee_amount' => $tour, 'ticket_fee_amount' => $ticket, 'boat_ferry_amount' => $boat,
            'pricing_membership_status' => $decision->level, 'vip_discount_rate_snapshot' => $rate,
            'vip_discount_setting_id' => $setting->id, 'vip_discount_amount_snapshot' => $discount, 'cash_amount' => $cash];
    }
}
