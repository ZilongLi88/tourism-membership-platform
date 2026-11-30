<?php

namespace App\Support\Services;

/** Closed logical-source allowlist; no caller-controlled table names. */
enum SourceType: string
{
    case AuditLog = 'AuditLog';
    case AuthAccount = 'AuthAccount';
    case Booking = 'Booking';
    case BookingParticipant = 'BookingParticipant';
    case Customer = 'Customer';
    case Departure = 'Departure';
    case ManualVipGrant = 'ManualVipGrant';
    case MembershipHistory = 'MembershipHistory';
    case NotificationRecord = 'NotificationRecord';
    case Operator = 'Operator';
    case Payment = 'Payment';
    case ReferralBonusDay = 'ReferralBonusDay';
    case ReferralRelationship = 'ReferralRelationship';
    case ReferralRelationshipHistory = 'ReferralRelationshipHistory';
    case ReferralRewardEvent = 'ReferralRewardEvent';
    case Refund = 'Refund';
    case SunRedemptionAllocation = 'SunRedemptionAllocation';
    case SunReturn = 'SunReturn';
    case SunTransaction = 'SunTransaction';
    case SystemSetting = 'SystemSetting';
    case Tour = 'Tour';
    case TravelDayFact = 'TravelDayFact';
    case VipActivity = 'VipActivity';
    case VipActivityRegistration = 'VipActivityRegistration';

    public function table(): string
    {
        return match ($this) {
            self::AuditLog => 'audit_logs',
            self::AuthAccount => 'auth_accounts',
            self::Booking => 'bookings',
            self::BookingParticipant => 'booking_participants',
            self::Customer => 'customers',
            self::Departure => 'departures',
            self::ManualVipGrant => 'manual_vip_grants',
            self::MembershipHistory => 'membership_history',
            self::NotificationRecord => 'notifications',
            self::Operator => 'operators',
            self::Payment => 'payments',
            self::ReferralBonusDay => 'referral_bonus_days',
            self::ReferralRelationship => 'referral_relationships',
            self::ReferralRelationshipHistory => 'referral_relationship_history',
            self::ReferralRewardEvent => 'referral_reward_events',
            self::Refund => 'refunds',
            self::SunRedemptionAllocation => 'sun_redemption_allocations',
            self::SunReturn => 'sun_returns',
            self::SunTransaction => 'sun_transactions',
            self::SystemSetting => 'system_settings',
            self::Tour => 'tours',
            self::TravelDayFact => 'travel_day_facts',
            self::VipActivity => 'vip_activities',
            self::VipActivityRegistration => 'vip_activity_registrations',
        };
    }
}
