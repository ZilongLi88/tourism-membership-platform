<?php

use App\Enums\AuditActorKind;
use App\Services\ReferralService;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\CatalogFoundation;

require __DIR__.'/seed-a6-customer-browser.php';
foreach ([1, 2, 3, 4] as $number) {
    $tour = CatalogFoundation::tour('Travel Attendance '.$number);
    $departure = CatalogFoundation::departure($tour, at: '2026-10-01T13:00:00+13:00', extra: ['ends_at' => '2026-10-03T17:00:00+13:00', 'end_date' => '2026-10-03']);
    $customer = (string) Str::uuid();
    $booking = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $customer] + ($number === 3
        ? ['display_name' => 'Consequence Member', 'phone' => '+64215550123', 'phone_verified_at' => '2026-01-01', 'date_of_birth' => '1990-02-03', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']
        : ['display_name' => '出行旅客 '.$number]));
    if ($number === 3) {
        DB::table('auth_accounts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $customer, 'password' => Hash::make('consequence-password')]);
        foreach (range(1, 10) as $day) {
            DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $customer, 'travel_date' => sprintf('2026-09-%02d', $day),
                'source_type' => 'historical_import', 'source_reference' => 'verified manifest', 'source_key' => (string) Str::uuid(), 'source_note' => 'Verified prior travel',
                'imported_at' => '2026-09-20', 'verified_by' => DB::table('operators')->value('id'), 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
        }
    }

    DB::table('bookings')->insert(['id' => $booking, 'departure_id' => $departure, 'booker_customer_id' => $customer, 'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    DB::table('booking_participants')->insert(['id' => (string) Str::uuid(), 'booking_id' => $booking, 'customer_id' => $customer, 'participant_identity_snapshot' => '出行旅客 '.$number, 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100', 'ticket_fee_amount' => '10', 'cash_amount' => '110', 'suns_used_total' => 0, 'sun_discount_amount_total' => '0', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
}
$actor = new ActorContext(AuditActorKind::Operator, DB::table('operators')->value('id'));
$op = new OperationContext((string) Str::uuid(), $actor, 'referral-v1', new JsonObject((object) []), app(Clock::class));
app(ReferralService::class)->establish($op, new RelationshipEvidence($customer, $account->customer_id, 'verified-browser-referral', 'Explicit verified relationship', CarbonImmutable::parse('2026-09-01')));
echo "A10_TRAVEL_FIXTURE_COMPLETE\n";
