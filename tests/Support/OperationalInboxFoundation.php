<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Persisted-source fixtures only; no application review authority. */
final class OperationalInboxFoundation
{
    public static function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id] + $values);

        return $id;
    }

    public static function audit(string $operator, string $type, string $id, string $action, array $after, string $at = '2026-10-15T02:00:00Z'): string
    {
        return self::insert('audit_logs', ['entity_type' => $type, 'entity_id' => $id, 'action' => $action,
            'actor_kind' => 'Operator', 'performed_by' => $operator, 'performed_at' => $at,
            'reason' => 'PRIVATE identity bank evidence', 'operation_key' => (string) Str::uuid(), 'after_values' => json_encode($after)]);
    }

    public static function sources(string $customer, string $operator): array
    {
        $booking = MemberPortalFoundation::booking($customer);
        $participant = DB::table('booking_participants')->where('booking_id', $booking)->value('id');
        $departure = DB::table('bookings')->where('id', $booking)->value('departure_id');
        DB::table('booking_participants')->where('id', $participant)->update(['travel_status' => 'Travelled', 'actual_completed_on' => '2026-10-01', 'completion_confirmed_at' => '2026-10-15T01:00:00Z',
            'completion_confirmed_by' => $operator, 'completion_source_key' => 'fixture:'.$participant,
            'settlement_status' => 'NeedsReview', 'last_settlement_error' => 'PRIVATE diagnostic']);
        MemberPortalFoundation::payment($booking, $customer);
        $payment = DB::table('payments')->where('booking_id', $booking)->value('id');
        $refund = self::insert('refunds', ['booking_id' => $booking, 'payment_id' => $payment, 'participant_id' => $participant,
            'confirmed_cash_refund_amount' => '20', 'actual_cash_refund_amount' => '20', 'confirmed_by' => $operator,
            'confirmed_at' => '2026-10-14', 'reason' => 'PRIVATE refund evidence', 'status' => 'Succeeded',
            'executed_at' => '2026-10-15', 'execution_reference' => 'PRIVATE bank reference', 'operation_key' => (string) Str::uuid(), 'source_key' => (string) Str::uuid()]);
        self::audit($operator, 'Refund', $refund, 'refund.execution-recorded', ['result' => ['outcome' => 'NeedsReview', 'status' => 'Succeeded']]);
        MemberPortalFoundation::travelDays($customer, 1);
        $fact = DB::table('travel_day_facts')->where('customer_id', $customer)->orderBy('id')->value('id');
        $impact = self::audit($operator, 'TravelDayFact', $fact, 'history.fact-correction', ['travel_date' => '2026-09-01', 'review_impacts' => ['requires_review' => true, 'membership_history_ids' => [], 'referral_event_ids' => []]]);
        self::insert('travel_day_facts', ['customer_id' => $customer, 'participant_id' => $participant, 'travel_date' => '2026-10-01', 'source_type' => 'system_trip', 'source_reference' => 'fixture:'.$participant, 'source_key' => 'trip-day:'.$participant.':2026-10-01', 'verified_by' => $operator, 'verified_at' => '2026-10-15T01:00:00Z', 'validity_status' => 'Valid']);
        $inviter = self::insert('customers', ['display_name' => 'Referral inviter']);
        $root = self::insert('referral_relationships', ['referred_customer_id' => $customer]);
        $version = self::insert('referral_relationship_history', ['relationship_id' => $root, 'version' => 1, 'new_referrer_customer_id' => $inviter,
            'relationship_status' => 'Confirmed', 'source_type' => 'admin_confirmation', 'source_reference' => 'PRIVATE reference', 'source_note' => 'PRIVATE note',
            'confirmed_at' => '2026-09-01', 'confirmed_by' => $operator, 'effective_from' => '2026-09-01', 'changed_by' => $operator, 'changed_at' => '2026-09-01', 'reason' => 'PRIVATE reason']);
        $event = self::insert('referral_reward_events', ['relationship_history_id' => $version, 'participant_id' => $participant,
            'referrer_customer_id_snapshot' => $inviter, 'referred_customer_id_snapshot' => $customer, 'first_qualifying_state_snapshot' => 'Unknown',
            'source_key' => (string) Str::uuid(), 'event_business_date' => '2026-10-01', 'eligibility_snapshot_at' => '2026-10-15',
            'registration_state_snapshot' => 'Guest', 'qualifying_travel_days' => 1, 'eligibility_outcome' => 'PendingDecision',
            'bonus_day_outcome' => 'PendingDecision', 'outcome_reason' => 'PRIVATE gate evidence', 'reward_rule_version' => 'fixture', 'processing_status' => 'NeedsReview']);

        return compact('booking', 'participant', 'departure', 'refund', 'fact', 'impact', 'event');
    }
}
