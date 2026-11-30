<?php

use App\Enums\AuditActorKind;
use App\Services\SettingsService;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFoundation;

require __DIR__.'/seed-a6-customer-browser.php';

$operator = DB::table('operators')->value('id');
$op = new OperationContext('a72-browser-setting', new ActorContext(AuditActorKind::Operator, $operator), 'browser-fixture', new JsonObject((object) []), app(Clock::class));
app(SettingsService::class)->appendVipDiscountVersion($op, '20', 'Explicit isolated test setting');
CatalogFoundation::departure(CatalogFoundation::tour('A72 Pricing Coast'), at: '2035-01-10T09:00:00+13:00', extra: ['tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
