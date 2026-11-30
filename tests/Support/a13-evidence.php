<?php

// Host-only fixture/evidence helper; never exposed as an HTTP endpoint.
use Carbon\CarbonImmutable;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
if (getenv('A13_BROWSER_CAPTURE') !== '1' || ! in_array($argv[1] ?? '', ['history', 'snapshot', 'deliver'], true)) {
    throw new RuntimeException('Explicit host-only acceptance mode required.');
}
$path = getenv('SCHEMA_OWNER_ENV_FILE');
if (! $path || ! is_file($path)) {
    throw new RuntimeException('Isolated fixture credentials required.');
}
$values = Dotenv::parse(file_get_contents($path));
$environment = [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '',
    'DB_HOST' => $values['DB_HOST'], 'DB_PORT' => $values['DB_PORT'],
    'DB_USERNAME' => $values['DB_RUNTIME_USERNAME'], 'DB_PASSWORD' => $values['DB_RUNTIME_PASSWORD'],
    'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array',
];
foreach ($environment as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated testing database required.');
}
$customer = DB::table('customers')->where('display_name', 'A13 Journey Member')->sole();
$directory = sys_get_temp_dir().'/tourism-a13-browser';
$meta = json_decode(file_get_contents($directory.'/metadata.json'), true, 512, JSON_THROW_ON_ERROR);
if ($argv[1] === 'history') {
    // Accepted historical fixture shape reused from A10, not browser-created travel.
    if (DB::table('travel_day_facts')->where('customer_id', $customer->id)->exists()) {
        throw new RuntimeException('Historical fixture must be installed exactly once.');
    }
    DB::transaction(function () use ($customer): void {
        foreach (range(1, 10) as $day) {
            DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $customer->id,
                'travel_date' => CarbonImmutable::now('Pacific/Auckland')->subDays(30 + $day)->toDateString(),
                'source_type' => 'historical_import', 'source_reference' => 'A13 verified fixture manifest', 'source_key' => (string) Str::uuid(),
                'source_note' => 'Trusted setup only; actual additional days use Admin attendance', 'imported_at' => now(),
                'verified_by' => DB::table('operators')->value('id'), 'verified_at' => now(), 'validity_status' => 'Valid']);
        }
    });
}
if ($argv[1] === 'deliver') {
    $counts = [];
    $processes = [];
    // Same real process harness as A12; source events are created by the journey.
    foreach (['notifications:dispatch-pending', 'queue:work', 'notifications:dispatch-pending', 'queue:work'] as $command) {
        $process = new Process([PHP_BINARY, __DIR__.'/A12RuntimeProcess.php'], dirname(__DIR__, 2), $environment + ['SCHEMA_OWNER_ENV_FILE' => false, 'SCHEMA_OWNER_ROLE' => false, 'DB_RUNTIME_USERNAME' => false, 'DB_RUNTIME_PASSWORD' => false]);
        $arguments = $command === 'queue:work' ? ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 60, '--tries' => 3] : ['--limit' => '100'];
        $process->setInput(json_encode(['command' => $command, 'arguments' => $arguments, 'mode' => 'normal', 'at' => $meta['after']], JSON_THROW_ON_ERROR));
        $process->setTimeout(30);
        $started = microtime(true);
        $process->run();
        if (! $process->isSuccessful()) {
            fwrite(STDERR, $command.': '.$process->getOutput());
            exit(1);
        }
        preg_match('/SQL_COUNT:(\d+)/', $process->getOutput(), $sql);
        preg_match('/Queued (\d+)/', $process->getOutput(), $queued);
        $processes[] = ['command' => $command, 'queries' => (int) ($sql[1] ?? 0), 'queued' => isset($queued[1]) ? (int) $queued[1] : null, 'milliseconds' => round((microtime(true) - $started) * 1000, 2)];
        $counts[] = DB::table('notifications')->where('recipient_customer_id', $customer->id)->count();
    }
    echo json_encode(['recipient_counts' => $counts, 'processes' => $processes], JSON_THROW_ON_ERROR);
    exit;
}
$booking = DB::table('bookings')->where('booker_customer_id', $customer->id)->first();
$participant = $booking ? DB::table('booking_participants')->where('booking_id', $booking->id)->first() : null;
echo json_encode([
    'registered' => $customer->registered_at !== null, 'active' => $customer->member_status,
    'accounts' => DB::table('auth_accounts')->where('customer_id', $customer->id)->count(),
    'booking' => $booking?->id, 'booking_status' => $booking?->status,
    'price' => $participant ? array_intersect_key((array) $participant, array_flip(['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount', 'cash_amount', 'price_snapshot_at', 'pricing_membership_status', 'vip_discount_setting_id', 'vip_discount_rate_snapshot', 'vip_discount_amount_snapshot'])) : null,
    'payments' => $booking ? DB::table('payments')->where('booking_id', $booking->id)->count() : 0,
    'facts' => DB::table('travel_day_facts')->where('customer_id', $customer->id)->count(),
    'rewards' => DB::table('sun_transactions')->where('customer_id', $customer->id)->orderBy('business_date')->get(['signed_suns', 'business_date', 'membership_level_snapshot', 'source_travel_day_fact_id', 'membership_history_id']),
    'registrations' => DB::table('vip_activity_registrations')->where('customer_id', $customer->id)->pluck('registration_status'),
    'notifications' => DB::table('notifications')->where('recipient_customer_id', $customer->id)->get(['id', 'delivery_status', 'notification_type', 'source_id', 'source_key']),
    'daily_membership' => DB::table('membership_history')->where('customer_id', $customer->id)->where('change_type', 'daily_evaluation')->orderBy('evaluated_on')->get(['evaluated_on', 'new_level', 'qualifying_days']),
    'source_audits' => DB::table('audit_logs')->whereIn('entity_id', array_filter([$customer->id, $booking?->id, $participant?->id]))->pluck('action'),
    'departure_status' => DB::table('departures')->where('id', $meta['departure'])->value('status'),
    'pending_jobs' => DB::table('jobs')->count(),
    'failed_jobs' => DB::table('failed_jobs')->count(),
    'audit_count' => DB::table('audit_logs')->count(),
], JSON_THROW_ON_ERROR);
