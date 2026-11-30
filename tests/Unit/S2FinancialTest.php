<?php

use App\Enums\ProcessingStatus;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Support\Financial\CashSource;
use App\Support\Financial\ReceiptInput;
use App\Support\Financial\RefundAuthorization;
use App\Support\Financial\RefundExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses()->group('services', 's2');

it('rejects float nonfinite negative zero and excess precision receipt money before persistence', function ($amount) {
    expect(fn () => new ReceiptInput((string) Str::uuid(), new CashSource('bank', 'row'), $amount, CarbonImmutable::parse('2026-09-13'), 'Verified', payerDescription: 'Payer'))
        ->toThrow(InvalidArgumentException::class);
})->with([0.1, 'NaN', 'Infinity', '-0.01', '0', '1.001', '1000000000000.00']);

it('validates explicit sources and independent actual execution evidence', function () {
    expect(fn () => new CashSource('', 'row'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new RefundExecution(ProcessingStatus::Succeeded, 'Clicked'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new RefundExecution(ProcessingStatus::Pending, 'Unsupported'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new RefundExecution(ProcessingStatus::Failed, 'Failure', 0.1))->toThrow(InvalidArgumentException::class);
    $source = new CashSource('bank', 'row');
    $receipt = new ReceiptInput((string) Str::uuid(), $source, '999999999999.99', CarbonImmutable::parse('2026-09-13'), 'Verified', payerDescription: 'Payer');
    expect($receipt->amount)->toBe('999999999999.99')->and((new CashSource('bank', 'row'))->key('receipt'))->toBe($source->key('receipt'))
        ->and((new CashSource('another bank', 'row'))->key('receipt'))->not->toBe($source->key('receipt'));
    $zero = new RefundAuthorization((string) Str::uuid(), (string) Str::uuid(), $source, '0', (string) Str::uuid(), 'Explicit zero', 'Source verified');
    expect($zero->amount)->toBe('0.00');
});

it('exposes exactly the five S2 public operations without later workflow orchestration', function () {
    foreach ([PaymentService::class => ['paymentSummary', 'recordReceipt'], RefundService::class => ['authorizeRefund', 'reconcileExecution', 'recordExecution']] as $class => $expected) {
        $actual = array_map(fn ($m) => $m->name, array_filter((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($m) => ! $m->isConstructor()));
        sort($actual);
        expect($actual)->toBe($expected);
    }
    // S6 Booking and S8 Phase A catalog are approved; unrelated workflow gates stay closed.
    foreach (['WalletService'] as $later) {
        expect(class_exists('App\\Services\\'.$later))->toBeFalse();
    }
});
