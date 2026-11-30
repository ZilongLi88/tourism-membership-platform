<?php

namespace App\Data\Admin;

use App\Support\Presentation\AucklandDates;
use stdClass;

/** Fixed read contracts, not arbitrary model or database-column serialization. */
final readonly class AdminHistoryItem
{
    public const FIELDS = [
        'trips' => ['id', 'title', 'booking_status', 'departure_status', 'starts_at', 'ends_at', 'booker'],
        'participants' => ['id', 'participant_identity_snapshot', 'booking_id', 'travel_status', 'actual_completed_on', 'settlement_status', 'registration_state_snapshot', 'member_status_snapshot', 'membership_level_snapshot', 'tour_fee_amount', 'ticket_fee_amount', 'cash_amount', 'currency'],
        'travel' => ['id', 'travel_date', 'source_type', 'validity_status', 'participant_id', 'source_reference', 'verified_at'],
        'membership' => ['id', 'change_type', 'evaluated_on', 'effective_at', 'new_member_status', 'new_level', 'rolling_level', 'qualification_source', 'actual_travel_days', 'referral_bonus_days', 'qualifying_days'],
        'manual-vip' => ['id', 'granted_at', 'effective_from', 'expires_at', 'revoked_at', 'withdrawal_date', 'reason'],
        'suns' => ['id', 'transaction_type', 'signed_suns', 'business_date', 'posted_at', 'source_booking_id', 'source_participant_id', 'reward_rate', 'membership_level_snapshot'],
        'referrals' => ['id', 'relationship_id', 'referred_customer_id', 'old_referrer_customer_id', 'new_referrer_customer_id', 'version', 'relationship_status', 'effective_from', 'changed_at'],
        'referral-events' => ['id', 'referrer_customer_id_snapshot', 'referred_customer_id_snapshot', 'event_business_date', 'eligibility_outcome', 'bonus_day_outcome', 'processing_status', 'calculated_suns'],
        'payments' => ['id', 'booking_id', 'amount_received', 'currency', 'received_at'],
        'refunds' => ['id', 'booking_id', 'confirmed_cash_refund_amount', 'actual_cash_refund_amount', 'status', 'confirmed_at', 'executed_at'],
    ];

    public function __construct(private string $section, private stdClass $row) {}

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        $data = [];
        foreach (self::FIELDS[$this->section] as $field) {
            $value = $this->row->$field;
            $data[$field] = $value === null ? null : (in_array($field, ['starts_at', 'ends_at', 'verified_at', 'effective_at', 'granted_at', 'effective_from', 'expires_at', 'revoked_at', 'posted_at', 'changed_at', 'received_at', 'confirmed_at', 'executed_at'], true)
                ? AucklandDates::instant($value)['label'] : (is_bool($value) ? ($value ? 'booker' : 'participant') : (string) $value));
        }

        return $data;
    }
}
