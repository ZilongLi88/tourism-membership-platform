<?php

use App\Enums\AuditActorKind;
use App\Services\SettingsService;
use App\Support\Bookings\BookingPricing;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\MemberPortalFoundation as Portal;
use Tests\Support\PricingSettingsDatabase;

beforeEach(function () {
    PricingSettingsDatabase::open();
    CarbonImmutable::setTestNow('2026-10-21T00:00:00Z');
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator)->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
});
afterEach(function () {
    CarbonImmutable::setTestNow();
    PricingSettingsDatabase::close();
});
function precisionOp($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'precision-test', new JsonObject((object) []), app(Clock::class));
}
function precisionInput($test, string $kind, string $value, string $mode = 'update'): array
{
    $props = $test->get('/admin/settings')->assertOk()->viewData('page')['props'];

    return $kind === 'vip'
        ? ['operation_key' => $props['vip']['operation_key'], 'value' => $value, 'reason' => 'Approved test policy', 'mode' => $mode, 'confirmed' => true]
        : ['operation_key' => $props['operation_key'], 'value' => $value, 'reason' => 'Approved test policy'];
}
it('enforces new ranges and lexical precision at both HTTP and service boundaries', function (string $kind, array $valid, array $invalid) {
    $service = app(SettingsService::class);
    $method = $kind === 'vip' ? 'appendVipDiscountVersion' : 'appendSunValueVersion';
    $path = '/admin/settings/'.($kind === 'vip' ? 'vip-discount' : 'sun-value');
    $baseline = $kind === 'vip' ? '10.0' : '1.00';
    $this->post($path, precisionInput($this, $kind, $baseline, 'initialize'))->assertRedirect();
    foreach ($invalid as $value) {
        $this->postJson($path, precisionInput($this, $kind, $value))->assertUnprocessable();
        expect(fn () => $service->$method(precisionOp($this), $value, 'Invalid policy'))->toThrow(InvalidArgumentException::class);
    }
    expect(DB::table('system_settings')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe(1);
    foreach ($valid as $i => $value) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-21T00:00:00Z')->addSeconds($i + 1));
        $input = precisionInput($this, $kind, $value);
        $this->post($path, $input)->assertRedirect();
        $this->post($path, $input)->assertRedirect();
        $this->postJson($path, array_replace($input, ['reason' => 'Conflicting intent']))->assertStatus(409);
    }
    expect(DB::table('system_settings')->count())->toBe(count($valid) + 1)
        ->and(DB::table('audit_logs')->where('performed_by', $this->operator->operator_id)->count())->toBe(count($valid) + 1);
})->with([
    ['vip', ['0', '9.5', '10', '10.0', '100'], ['-1', '9.55', '10.001', '100.1', '10.00']],
    ['sun', ['0.01', '0.50', '1', '1.00', '5.25', '10.00'], ['0', '-1', '0.001', '1.001', '10.01', '1.000']],
]);
it('refuses missing reasons and unauthorized Sun setting updates', function () {
    $input = precisionInput($this, 'sun', '1.00');
    $this->postJson('/admin/settings/sun-value', array_replace($input, ['reason' => '']))->assertUnprocessable();
    expect(fn () => app(SettingsService::class)->appendSunValueVersion(precisionOp($this), '1.00', ' '))->toThrow(InvalidArgumentException::class);
    $customer = ApplicationFoundation::account();
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40))->actingAs($customer);
    $this->postJson('/admin/settings/sun-value', $input)->assertForbidden();
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});
it('preserves exact historical settings and completed service replay under the new input rules', function (string $kind, string $raw) {
    $key = $kind === 'vip' ? SettingsService::VIP_KEY : 'sun_nzd_value';
    $action = $kind === 'vip' ? 'vip-discount.changed' : 'sun-value.changed';
    $method = $kind === 'vip' ? 'appendVipDiscountVersion' : 'appendSunValueVersion';
    $effective = $kind === 'vip' ? 'effectiveVipDiscount' : 'effectiveSunValue';
    $op = precisionOp($this);
    $id = (string) Str::uuid();
    $evidence = app(ServiceEvidence::class);
    // Reconstruct pre-refinement committed evidence in connection-private tables only.
    (new Transactions(DB::connection()))->run($op, function ($scope) use ($id, $key, $raw, $action, $evidence, $op) {
        DB::table('system_settings')->insert(['id' => $id, 'setting_key' => $key, 'version' => 1, 'value_type' => 'decimal', 'value' => $raw,
            'effective_from' => now(), 'changed_at' => now(), 'changed_by' => $this->operator->operator_id, 'reason' => 'Historical policy']);
        $evidence->record($scope, new OperationIds, new SourceReference(SourceType::SystemSetting, $id), $action, 'Historical policy',
            $evidence->input($op, new JsonObject((object) ['value' => $raw, 'reason' => 'Historical policy'])), new JsonObject((object) ['id' => $id]));
    });
    $before = DB::table('system_settings')->first();
    $service = app(SettingsService::class);
    expect($service->$effective(CarbonImmutable::now())->value)->toBe($raw)
        ->and($service->$method($op, $raw, 'Historical policy')->id)->toBe($id);
    expect(fn () => $service->$method(precisionOp($this), $raw, 'New policy'))->toThrow(InvalidArgumentException::class);
    CarbonImmutable::setTestNow('2026-10-21T00:00:01Z');
    $service->$method(precisionOp($this), $kind === 'vip' ? '9.5' : '5.25', 'New allowed policy');
    expect($service->$effective(CarbonImmutable::parse('2026-10-21T00:00:00Z'))->value)->toBe($raw)
        ->and(DB::table('system_settings')->where('id', $id)->first())->toEqual($before);
    $props = $this->get('/admin/settings')->assertOk()->viewData('page')['props'];
    expect(($kind === 'vip' ? $props['vip'] : $props)['versions']['items'][1]['value'])->toBe($raw);
})->with([['vip', '9.550000'], ['sun', '0.123456'], ['sun', '12.500000']]);
it('keeps Tour Fee only pricing and exact Sun calculations without rewriting snapshots or wallet history', function () {
    $customer = ApplicationFoundation::account();
    Portal::travelDays($customer->customer_id, 12);
    Portal::booking($customer->customer_id);
    Portal::suns($customer->customer_id, 20);
    $booking = DB::table('booking_participants')->get()->toJson();
    $wallet = DB::table('sun_transactions')->get()->toJson();
    $settings = app(SettingsService::class);
    $settings->appendVipDiscountVersion(precisionOp($this), '10.0', 'Initial discount');
    $settings->appendSunValueVersion(precisionOp($this), '1.00', 'Initial unit value');
    CarbonImmutable::setTestNow('2026-10-21T00:00:01Z');
    $vip = $settings->appendVipDiscountVersion(precisionOp($this), '9.5', 'New discount');
    $sun = $settings->appendSunValueVersion(precisionOp($this), '5.25', 'New unit value');
    $price = (new Transactions(DB::connection()))->run(precisionOp($this), fn ($scope) => app(BookingPricing::class)->capture($scope,
        (object) ['tour_fee_amount' => '120.00', 'ticket_fee_amount' => '20.00', 'boat_ferry_amount' => '30.00'], $customer->customer_id, CarbonImmutable::now()));
    expect($price['vip_discount_amount_snapshot'])->toBe('11.40')->and($price['cash_amount'])->toBe('158.60')
        ->and($price['vip_discount_setting_id'])->toBe($vip->id)
        ->and(ExactNumbers::allocationAmount(2, $sun->value))->toBe('10.50')
        ->and(ExactNumbers::allocationAmount(20, '0.123456'))->toBe('2.47')
        ->and(DB::table('booking_participants')->get()->toJson())->toBe($booking)
        ->and(DB::table('sun_transactions')->get()->toJson())->toBe($wallet);
});
