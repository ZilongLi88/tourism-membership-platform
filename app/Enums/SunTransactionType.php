<?php

namespace App\Enums;

enum SunTransactionType: string
{
    case OwnTravelReward = 'own_travel_reward';
    case ReferralTravelReward = 'referral_travel_reward';
    case Redemption = 'redemption';
    case RedemptionRefund = 'redemption_refund';
    case ManualAdjustment = 'manual_adjustment';
}
