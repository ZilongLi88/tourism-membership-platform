<?php

use App\Services\BookingService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Services\OperationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CatalogFoundation;

require __DIR__.'/seed-a7-booking-browser.php';
$departure = CatalogFoundation::departure(CatalogFoundation::tour('Lifecycle Operational Tour'), at: '2035-03-10T09:00:00+13:00', extra: ['capacity' => 10, 'tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
$customer = DB::table('customers')->where('display_name', 'Admin Review Customer')->first();
$identity = new BookingIdentity($customer->id, $customer->display_name, $customer->phone, 'Exact browser fixture');
$command = new BookingRequest((string) Str::uuid(), $departure, $identity, [new BookingTraveler((string) Str::uuid(), $identity), new BookingTraveler((string) Str::uuid(), $identity)]);
app(BookingService::class)->create(new OperationContext('a73-browser-create', $op->actor, 'browser-fixture', $op->command, $op->clock), $command);
echo "A7_LIFECYCLE_FIXTURE_COMPLETE\n";
