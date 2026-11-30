<?php

use App\Enums\AuditActorKind;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\SystemClock;
use Carbon\CarbonImmutable;

it('uses clamped calendar months and exclusive rolling lower boundary dates', function ($date, $lower) {
    $day = BusinessDate::parse($date);
    expect($day->rollingLowerBoundary()->value)->toBe($lower)->and($day->value)->toBe($date);
})->with([
    ['2026-03-31', '2025-03-31'], ['2024-02-29', '2023-02-28'],
    ['2025-02-28', '2024-02-28'], ['2026-09-12', '2025-09-12'],
]);

it('clamps only invalid destination days without end of month propagation', function () {
    expect(BusinessDate::parse('2026-03-31')->shiftMonths(-1)->value)->toBe('2026-02-28')
        ->and(BusinessDate::parse('2024-02-29')->shiftMonths(12)->value)->toBe('2025-02-28')
        ->and(BusinessDate::parse('2023-02-28')->shiftMonths(12)->value)->toBe('2024-02-28');
});

it('keeps calendar dates separate from UTC instants including Auckland DST', function () {
    $instant = CarbonImmutable::parse('2026-09-27T11:30:00Z');
    expect(BusinessDate::fromInstant($instant)->value)->toBe('2026-09-28')
        ->and($instant->format('Y-m-d'))->toBe('2026-09-27')
        ->and(BusinessDate::parse('2026-09-27')->midnightUtc()->format('Y-m-d H:i:sP'))->toBe('2026-09-26 12:00:00+00:00')
        ->and(BusinessDate::parse('2026-09-28')->midnightUtc()->format('Y-m-d H:i:sP'))->toBe('2026-09-27 11:00:00+00:00');
});

it('rejects invalid or timestamp-like calendar input', function ($date) {
    expect(fn () => BusinessDate::parse($date))->toThrow(InvalidArgumentException::class);
})->with(['2023-02-29', '2026-02-30', '2026-1-01', '0000-01-01', 'infinity', '2026-01-01T00:00:00Z']);

it('exposes a fresh immutable UTC clock', function () {
    $clock = new SystemClock;
    expect($clock->now())->toBeInstanceOf(CarbonImmutable::class)->and($clock->now()->timezoneName)->toBe('UTC');
});

it('preserves exact numeric storage strings and integer quantities', function () {
    expect(ExactNumbers::suns('2147483647'))->toBe(2147483647)
        ->and(ExactNumbers::suns('-2147483648'))->toBe(-2147483648)
        ->and(ExactNumbers::money('001.2'))->toBe('1.20')
        ->and(ExactNumbers::sunValue('0.335'))->toBe('0.335000')
        ->and(ExactNumbers::allocationAmount(3, '0.335000'))->toBe('1.01')
        ->and(ExactNumbers::sumMoney(['1.01', '1.01']))->toBe('2.02')
        ->and(ExactNumbers::sumSuns(['2147483647', '2147483647']))->toBe('4294967294');
});

it('rejects fractional float nonfinite or overflowing Suns before coercion', function ($value) {
    expect(fn () => ExactNumbers::suns($value))->toThrow(InvalidArgumentException::class);
})->with([1.0, 1.2, '1.0', '1e3', 'NaN', 'Infinity', '2147483648', '-2147483649', true, null]);

it('rejects nonexact financial representation', function ($value) {
    expect(fn () => ExactNumbers::money($value))->toThrow(InvalidArgumentException::class);
})->with([1.0, 'NaN', 'Infinity', '1e2', '0.001', '1000000000000.00', ' 1.00', true]);

it('validates value and allocation representation without choosing spending policy', function () {
    expect(fn () => ExactNumbers::sunValue('0'))->toThrow(InvalidArgumentException::class);
    expect(fn () => ExactNumbers::sunValue('0.0000001'))->toThrow(InvalidArgumentException::class);
    expect(fn () => ExactNumbers::allocationAmount(-1, '1.00'))->toThrow(InvalidArgumentException::class);
    expect(ExactNumbers::allocationAmount(0, '1'))->toBe('0.00')->and(ExactNumbers::money('-1.00'))->toBe('-1.00');
});

it('compares canonical immutable JSON while preserving scalar and object list types', function () {
    $input = (object) ['b' => (object) ['z' => 2, 'a' => '1.00'], 'a' => []];
    $json = new JsonObject($input);
    $input->b->a = 'changed';
    $same = new JsonObject((object) ['a' => [], 'b' => (object) ['a' => '1.00', 'z' => 2]]);
    $json->assertSame($same);
    expect($json->json)->toBe($same->json);
    expect(fn () => $json->assertSame(new JsonObject((object) ['a' => (object) []])))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => new JsonObject((object) ['amount' => 1.2]))->toThrow(InvalidArgumentException::class);
    expect(fn () => new JsonObject((object) ['nested' => (object) ['password' => 'secret']]))->toThrow(InvalidArgumentException::class);
    expect(fn () => new JsonObject((object) ['_schema_xact_id' => '123']))->toThrow(InvalidArgumentException::class);
});

it('validates explicit actor and source contracts without assigning business policy', function () {
    expect(fn () => new ActorContext(AuditActorKind::Operator))->toThrow(InvalidArgumentException::class);
    expect(fn () => new ActorContext(AuditActorKind::System, '00000000-0000-4000-8000-000000000001'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new SourceReference(SourceType::Customer, 'not-a-uuid'))->toThrow(InvalidArgumentException::class);
    $source = new SourceReference(SourceType::Customer, '00000000-0000-4000-8000-000000000001');
    $message = new NotificationMessage($source, 'explicit-occurrence', $source->id, 'explicit-type', new JsonObject((object) []));
    expect($message->sourceKey)->toBe('Customer:'.$source->id.':explicit-occurrence')->and(SourceType::cases())->toHaveCount(24);
});
