<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MemberPortalFoundation
{
    public static function booking(string $booker, ?string $traveler = null, string $status = 'Pending', string $at = '2035-01-10T09:00:00+13:00'): string
    {
        $departure = CatalogFoundation::departure(CatalogFoundation::tour('会员海岸旅程'), at: $at);
        $id = (string) Str::uuid();
        DB::table('bookings')->insert(['id' => $id, 'departure_id' => $departure, 'booker_customer_id' => $booker, 'status' => $status, 'created_at' => '2019-01-01T00:00:00Z',
            'confirmed_at' => $status === 'Completed' ? '2020-01-01T00:00:00Z' : null,
            'completed_at' => $status === 'Completed' ? '2020-01-10T00:00:00Z' : null,
            'cancelled_at' => $status === 'Cancelled' ? '2020-01-01T00:00:00Z' : null]);
        DB::table('booking_participants')->insert(['id' => (string) Str::uuid(), 'booking_id' => $id, 'customer_id' => $traveler ?? $booker,
            'participant_identity_snapshot' => 'Private traveler name', 'travel_status' => 'Booked', 'status_recorded_at' => now(),
            'tour_fee_amount' => '90.00', 'ticket_fee_amount' => '10.00', 'cash_amount' => '100.00', 'suns_used_total' => 0,
            'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => now(), 'currency' => 'NZD']);

        return $id;
    }

    public static function operator(): string
    {
        $id = (string) Str::uuid();
        DB::table('operators')->insert(['id' => $id, 'display_name' => 'Private Staff', 'role_reference' => 'Admin']);

        return $id;
    }

    public static function suns(string $customer, int $quantity): string
    {
        $id = (string) Str::uuid();
        // Historical ledger fixture only; no adjustment capability is added to the application.
        $operator = self::operator();
        DB::transaction(function () use ($id, $customer, $quantity, $operator) {
            DB::table('sun_transactions')->insert(['id' => $id, 'customer_id' => $customer, 'transaction_type' => 'manual_adjustment',
                'signed_suns' => $quantity, 'operation_key' => $id, 'source_key' => $id, 'business_date' => '2026-10-01',
                'performed_by' => $operator, 'reason' => 'Private historical evidence']);
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'entity_type' => 'SunTransaction', 'entity_id' => $id, 'action' => 'fixture',
                'actor_kind' => 'Operator', 'performed_by' => $operator, 'performed_at' => now(), 'reason' => 'Private historical evidence',
                'operation_key' => $id, 'after_values' => json_encode(['customer_id' => $customer, 'signed_suns' => $quantity, 'correction_of_transaction_id' => null])]);
        });

        return $id;
    }

    public static function travelDays(string $customer, int $count): void
    {
        $operator = self::operator();
        for ($i = 1; $i <= $count; $i++) {
            $id = (string) Str::uuid();
            DB::table('travel_day_facts')->insert(['id' => $id, 'customer_id' => $customer, 'travel_date' => sprintf('2026-09-%02d', $i),
                'source_type' => 'manual_verified_history', 'source_reference' => $id, 'source_key' => $id, 'verified_by' => $operator,
                'verified_at' => now(), 'evidence_note' => 'Private proof', 'validity_status' => 'Valid']);
        }
    }

    public static function grant(string $customer, string $expires = '2027-01-01T00:00:00+13:00'): string
    {
        $id = (string) Str::uuid();
        DB::table('manual_vip_grants')->insert(['id' => $id, 'customer_id' => $customer, 'granted_at' => CarbonImmutable::parse($expires)->subYear()->subDay()->toIso8601String(),
            'effective_from' => CarbonImmutable::parse($expires)->setTimezone('Pacific/Auckland')->subYear()->toIso8601String(), 'expires_at' => $expires, 'granted_by' => self::operator(),
            'reason' => 'Private grant rationale', 'source_key' => $id]);

        return $id;
    }

    public static function payment(string $booking, string $customer): void
    {
        $id = (string) Str::uuid();
        DB::table('payments')->insert(['id' => $id, 'booking_id' => $booking, 'payer_customer_id' => $customer, 'amount_received' => '75.25',
            'currency' => 'NZD', 'received_at' => now(), 'confirmed_at' => now(), 'confirmed_by' => self::operator(),
            'operation_key' => $id, 'source_key' => $id]);
    }
}
