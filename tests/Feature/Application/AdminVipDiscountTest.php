<?php

use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\PricingSettingsDatabase;

beforeEach(function () {
    PricingSettingsDatabase::open();
    CarbonImmutable::setTestNow('2026-10-04T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->customer = Customers::account();
    $this->base = '/admin/customers/'.$this->customer->customer_id;
    $this->actingAs($this->operator);
});
afterEach(function () {
    CarbonImmutable::setTestNow();
    PricingSettingsDatabase::close();
});

function vipSettingsProps($test): array
{
    return $test->get('/admin/settings')->assertOk()->viewData('page')['props'];
}
function vipSettingsInput($test, string $mode = 'initialize', string $value = '10'): array
{
    return ['operation_key' => vipSettingsProps($test)['vip']['operation_key'], 'mode' => $mode, 'value' => $value, 'reason' => 'Verified policy change', 'confirmed' => true];
}
it('requires explicit initialization and records operator audit and safe replay', function () {
    $page = vipSettingsProps($this);
    expect($page['vip']['current'])->toBeNull()->and(DB::table('system_settings')->count())->toBe(0);
    $input = vipSettingsInput($this);
    $this->post('/admin/settings/vip-discount', $input)->assertRedirect('/admin/settings');
    $row = DB::table('system_settings')->where('setting_key', SettingsService::VIP_KEY)->first();
    expect($row->value)->toBe('10.000000')->and($row->version)->toBe(1)->and($row->changed_by)->toBe($this->operator->operator_id);
    expect(DB::table('audit_logs')->where('action', 'vip-discount.changed')->value('performed_by'))->toBe($this->operator->operator_id);
    CarbonImmutable::setTestNow('2026-10-04T00:00:01Z');
    $this->post('/admin/settings/vip-discount', vipSettingsInput($this, 'update', '15'))->assertRedirect();
    $this->post('/admin/settings/vip-discount', $input)->assertRedirect();
    $this->postJson('/admin/settings/vip-discount', array_replace($input, ['reason' => 'Different intent']))->assertStatus(409);
    expect(DB::table('system_settings')->count())->toBe(2)->and(DB::table('audit_logs')->where('action', 'vip-discount.changed')->count())->toBe(2)
        ->and(DB::table('system_settings')->where('id', $row->id)->first())->toEqual($row);
    expect(app(SettingsService::class)->effectiveVipDiscount(CarbonImmutable::parse('2026-10-04T00:00:00Z'))->value)->toBe('10.000000');
    $page = vipSettingsProps($this);
    expect($page['vip']['current']['value'])->toBe('15.000000')->and($page['vip']['current']['operator_name'])->toBe('Foundation Operator')->and($page['vip']['versions']['items'])->toHaveCount(2);
});
it('refuses update before initialization without audit writes', function () {
    $this->postJson('/admin/settings/vip-discount', vipSettingsInput($this, 'update', '20'))->assertUnprocessable();
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);

});
it('validates exact percentage boundaries and required confirmation', function () {
    $input = vipSettingsInput($this);
    foreach (['0', '20', '-1', '100.000001', '1.1234567', '1e1', 'NaN', ''] as $invalid) {
        $this->postJson('/admin/settings/vip-discount', array_replace($input, ['value' => $invalid]))->assertUnprocessable();
    }
    $this->postJson('/admin/settings/vip-discount', array_replace($input, ['confirmed' => false]))->assertUnprocessable();
    $this->postJson('/admin/settings/vip-discount', array_replace($input, ['reason' => '']))->assertUnprocessable();
    $this->post('/admin/settings/vip-discount', $input)->assertRedirect();
    $update = vipSettingsInput($this, 'update');
    foreach (['-1', '100.000001', '1.1234567', '1e1', 'NaN', 10.5] as $invalid) {
        $this->postJson('/admin/settings/vip-discount', array_replace($update, ['value' => $invalid]))->assertUnprocessable();
    }
    $this->postJson('/admin/settings/vip-discount', $update + ['effective_from' => '2020-01-01'])->assertUnprocessable();
    foreach (['0', '100', '9.5'] as $i => $valid) {
        CarbonImmutable::setTestNow('2026-10-04T00:00:0'.($i + 1).'Z');
        $this->post('/admin/settings/vip-discount', vipSettingsInput($this, 'update', $valid))->assertRedirect();
    }
    expect(DB::table('system_settings')->count())->toBe(4);
});
it('rejects wrong action keys unauthorized operators and Customers', function () {
    $input = vipSettingsInput($this);
    $input['operation_key'] = vipSettingsProps($this)['operation_key'];
    $this->postJson('/admin/settings/vip-discount', $input)->assertUnprocessable();
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Guide']);
    $this->postJson('/admin/settings/vip-discount', $input)->assertForbidden();
    $this->get('/admin/settings')->assertForbidden();
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->actingAs($this->customer)->postJson('/admin/settings/vip-discount', $input)->assertForbidden();
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});
it('paginates VIP history independently without altering the Sun setting', function () {
    $page = vipSettingsProps($this);
    $this->post('/admin/settings/sun-value', ['operation_key' => $page['operation_key'], 'value' => '1', 'reason' => 'Baseline'])->assertRedirect();
    $sun = DB::table('system_settings')->first();
    for ($i = 0; $i < 21; $i++) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-04T00:00:00Z')->addSeconds($i));
        $this->post('/admin/settings/vip-discount', vipSettingsInput($this, $i === 0 ? 'initialize' : 'update'))->assertRedirect();
    }
    $page = vipSettingsProps($this);
    expect($page['vip']['versions']['items'])->toHaveCount(20)->and($page['vip']['versions']['pagination']['next'])->toBe('/admin/settings?vip_page=2');
    $second = $this->get('/admin/settings?vip_page=2')->assertOk()->viewData('page')['props'];
    expect($second['vip']['versions']['items'])->toHaveCount(1)->and($second['vip']['current']['version'])->toBe(21)
        ->and(DB::table('system_settings')->where('id', $sun->id)->first())->toEqual($sun);
});

it('enforces CSRF and refuses unauthenticated writes without setting mutations', function () {
    $input = vipSettingsInput($this);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/admin/settings/vip-discount', $input)->assertStatus(419);
    $this->get('/admin/settings/vip-discount')->assertStatus(405);
    expect(DB::table('system_settings')->count())->toBe(0);
    $this->app->bind(PreventRequestForgery::class, PreventRequestForgery::class);
    auth()->logout();
    $this->flushSession();
    $this->postJson('/admin/settings/vip-discount', $input)->assertUnauthorized();
    expect(DB::table('system_settings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});
