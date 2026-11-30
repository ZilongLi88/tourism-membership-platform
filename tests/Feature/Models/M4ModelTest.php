<?php

use App\Enums\ProcessingStatus;
use App\Enums\SunTransactionType;
use App\Models\AuditLog;
use App\Models\BookingParticipant;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\SunRedemptionAllocation;
use App\Models\SunReturn;
use App\Models\SunTransaction;
use App\Models\SystemSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('models', 'm4');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test'
        || DB::selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
        throw new RuntimeException('M4 requires the isolated PostgreSQL database and schema owner.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    expect(DB::selectOne('SELECT session_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
});

afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::purge('pgsql_runtime');
});

function m4Ids(array $f): array
{
    return array_map(fn ($value) => $value instanceof Model ? $value->id : $value, $f);
}

function m4Adjustment(array $f, array $changes = []): SunTransaction
{
    return DB::transaction(function () use ($f, $changes) {
        $row = batch6Ledger(m4Ids($f), $changes);
        $ledger = m1Save(SunTransaction::class, $row);
        m1Save(AuditLog::class, ['entity_type' => 'SunTransaction', 'entity_id' => $ledger->id, 'action' => 'adjust',
            'after_values' => (object) ['customer_id' => $row['customer_id'], 'signed_suns' => $row['signed_suns'], 'correction_of_transaction_id' => $row['correction_of_transaction_id'] ?? null],
            'performed_by' => $row['performed_by'], 'actor_kind' => 'Operator', 'performed_at' => '2026-09-13', 'reason' => $row['reason'], 'operation_key' => $row['operation_key']]);

        return $ledger;
    });
}

function m4Fixture(bool $suppliedIds = false): array
{
    $f = m1FixtureWithoutSetting();
    $id = fn () => $suppliedIds ? ['id' => (string) Str::uuid7()] : [];
    $f['payment'] = m1Save(Payment::class, batch6Payment(m4Ids($f)) + $id());
    $f['setting'] = SystemSetting::forKey('sun_nzd_value')->first() ?? m1Save(SystemSetting::class, batch6Setting(m4Ids($f)));
    $f['credit'] = m4Adjustment($f);
    DB::transaction(function () use (&$f, $id) {
        $f['debit'] = m1Save(SunTransaction::class, batch6Redemption(m4Ids($f)) + $id());
        $f['allocation'] = m1Save(SunRedemptionAllocation::class, batch6Allocation(m4Ids($f)) + $id());
        $f['participant']->suns_used_total = 3;
        $f['participant']->sun_discount_amount_total = '1.01';
        $f['participant']->cash_amount = '118.99';
        $f['participant']->save();
    });
    $f['refund'] = m1Save(Refund::class, batch6Refund(m4Ids($f), ['suggested_cash_refund_amount' => '9.99']) + $id());
    $f['operation'] = (string) Str::uuid();
    $f['audit'] = m1Save(AuditLog::class, ['entity_type' => 'BookingParticipant', 'entity_id' => $f['participant']->id,
        'action' => 'cancel', 'performed_by' => $f['operator']->id, 'actor_kind' => 'Operator', 'performed_at' => '2026-09-15',
        'reason' => 'Explicit cancellation evidence', 'operation_key' => $f['operation']]);
    $f['return'] = m1Save(SunReturn::class, batch6Return(m4Ids($f), ['refund_id' => $f['refund']->id]) + $id());

    return $f;
}

function m4CompleteReturn(array $f): SunTransaction
{
    return DB::transaction(function () use ($f) {
        $ledger = m1Save(SunTransaction::class, batch6ReturnLedger(m4Ids($f), $f['return']->id, ['nzd_amount_snapshot' => '0.34']));
        $f['return']->status = ProcessingStatus::Succeeded;
        $f['return']->executed_at = '2026-09-17 01:02:03.123456';
        $f['return']->save();

        return $ledger;
    });
}

it('maps each M4 record with guarded UUID keys and no automatic timestamps', function (string $key, string $class, string $table) {
    $model = m4Fixture()[$key];
    expect($model)->toBeInstanceOf($class)->not->toBeInstanceOf(Pivot::class);
    expect($model->getTable())->toBe($table)->and($model->getKeyName())->toBe('id')
        ->and($model->getKeyType())->toBe('string')->and($model->getIncrementing())->toBeFalse()
        ->and(Str::isUuid($model->id, 4))->toBeTrue()->and($model->usesTimestamps())->toBeFalse()
        ->and($model->getCreatedAtColumn())->toBeNull()->and($model->getUpdatedAtColumn())->toBeNull()
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')->and($model->getGuarded())->toBe(['*'])
        ->and($model->getFillable())->toBe([])->and($model->getTouchedRelations())->toBe([])
        ->and($model->getConnectionName())->toBe('pgsql_runtime')->and((new $class)->getConnectionName())->toBeNull();
    expect(fn () => $model->fill(['id' => (string) Str::uuid()]))->toThrow(MassAssignmentException::class);
    expect($model->getAttributes())->not->toHaveKeys(['created_at', 'updated_at']);
    $before = $model->getRawOriginal();
    $model->save();
    expect($model->refresh()->getRawOriginal())->toBe($before);
})->with([
    ['payment', Payment::class, 'payments'], ['refund', Refund::class, 'refunds'], ['debit', SunTransaction::class, 'sun_transactions'],
    ['allocation', SunRedemptionAllocation::class, 'sun_redemption_allocations'], ['return', SunReturn::class, 'sun_returns'],
]);

it('covers each approved cast and nullable branch without altering raw snapshot values', function (string $class) {
    $plan = file_get_contents(base_path('tests/Fixtures/Contracts/model-mappings.md'));
    preg_match('/### 5\.\d+\. '.class_basename($class).' → `\w+`\n(.*?)(?=\n### |\n## )/s', $plan, $section);
    preg_match_all('/^\| `([^`]+)` \| (.*?) \|/m', $section[1], $rows, PREG_SET_ORDER);
    $model = new $class;
    foreach ($rows as $row) {
        if ($row[1] === 'string (no cast)') {
            continue;
        }
        $cast = str_ends_with($row[1], '::class') ? 'App\\Enums\\'.substr($row[1], 0, -7) : $row[1];
        preg_match_all('/`(\w+)(\?)?`/', $row[2], $columns, PREG_SET_ORDER);
        foreach ($columns as $column) {
            $field = $column[1];
            expect($model->getCasts()[$field])->toBe($cast);
            if (isset($column[2])) {
                $model->setRawAttributes([$field => null]);
                expect($model->$field)->toBeNull();
            }
            if (enum_exists($cast)) {
                foreach ($cast::cases() as $case) {
                    $model->setRawAttributes([$field => $case->value]);
                    expect($model->$field)->toBe($case)->and($model->toArray()[$field])->toBe($case->value);
                }
                expect(fn () => $model->setAttribute($field, 'unknown-code'))->toThrow(ValueError::class);
            } elseif ($cast === 'boolean') {
                foreach ([true, false] as $value) {
                    $model->setRawAttributes([$field => $value]);
                    expect($model->$field)->toBe($value)->and($model->toArray()[$field])->toBe($value);
                }
            } elseif ($cast === 'integer') {
                $model->setRawAttributes([$field => '2147483647']);
                expect($model->$field)->toBe(2147483647);
            } elseif ($cast === 'decimal:6') {
                $model->setRawAttributes([$field => '999999.123456']);
                expect($model->$field)->toBe('999999.123456');
            } elseif ($cast === 'decimal:2') {
                $model->setRawAttributes([$field => '999999999999.99']);
                expect($model->$field)->toBe('999999999999.99');
            } elseif ($cast === 'immutable_datetime') {
                $model->setRawAttributes([$field => '2026-09-15 01:02:03.123456+00']);
                expect($model->$field)->toBeInstanceOf(CarbonImmutable::class)->and($model->toArray()[$field])->toBe('2026-09-15T01:02:03.123456Z');
            } elseif ($cast === 'immutable_date:Y-m-d') {
                $model->setRawAttributes([$field => '2024-02-29']);
                expect($model->$field)->toBeInstanceOf(CarbonImmutable::class)->and($model->toArray()[$field])->toBe('2024-02-29');
            } elseif ($cast === 'object') {
                $model->setRawAttributes([$field => '{}']);
                expect($model->$field)->toBeInstanceOf(stdClass::class)->and(json_encode($model->$field))->toBe('{}');
            }
        }
    }
})->with([Payment::class, Refund::class, SunTransaction::class, SunRedemptionAllocation::class, SunReturn::class]);

it('loads financial ownership allocation and correction pairs across independent owner graphs', function () {
    $graphs = [m4Fixture(), m4Fixture()];
    foreach ($graphs as &$f) {
        $f['returnLedger'] = m4CompleteReturn($f);
        $f['correction'] = m4Adjustment($f, ['signed_suns' => -1, 'correction_of_transaction_id' => $f['credit']->id]);
    }
    unset($f);
    $edges = [
        ['payment', 'booking', 'booking', 'payments'], ['payment', 'payer', 'customer', 'paymentsAsPayer'], ['payment', 'confirmedBy', 'operator', 'confirmedPayments'],
        ['refund', 'booking', 'booking', 'refunds'], ['refund', 'payment', 'payment', 'refunds'], ['refund', 'participant', 'participant', 'refunds'], ['refund', 'confirmedBy', 'operator', 'confirmedRefunds'],
        ['credit', 'customer', 'customer', 'sunTransactions'], ['debit', 'sourceBooking', 'booking', 'sunTransactions'],
        ['returnLedger', 'sourceParticipant', 'participant', 'sunTransactions'], ['returnLedger', 'originalRedemption', 'debit', 'returnTransactions'],
        ['returnLedger', 'sunReturn', 'return', 'sunTransaction'], ['correction', 'correctedTransaction', 'credit', 'corrections'],
        ['debit', 'settingVersion', 'setting', 'sunTransactions'], ['credit', 'performedBy', 'operator', 'performedSunTransactions'],
        ['allocation', 'redemptionTransaction', 'debit', 'redemptionAllocations'], ['allocation', 'participant', 'participant', 'redemptionAllocations'],
        ['allocation', 'settingVersion', 'setting', 'redemptionAllocations'], ['return', 'originalAllocation', 'allocation', 'sunReturns'],
        ['return', 'refund', 'refund', 'sunReturns'], ['return', 'cancellationAudit', 'audit', 'sunReturns'], ['return', 'confirmedBy', 'operator', 'confirmedSunReturns'],
    ];
    foreach ($edges as [$source, $forward, $target, $inverse]) {
        $children = $graphs[0][$source]::with($forward)->findMany(array_map(fn ($f) => $f[$source]->id, $graphs))->keyBy('id');
        $parents = $graphs[0][$target]::with($inverse)->findMany(array_map(fn ($f) => $f[$target]->id, $graphs))->keyBy('id');
        foreach ($graphs as $f) {
            expect($children[$f[$source]->id]->$forward->id)->toBe($f[$target]->id)
                ->and($f[$source]->fresh()->$forward->id)->toBe($f[$target]->id);
            if ($inverse === 'sunTransaction') {
                expect($parents[$f[$target]->id]->$inverse->id)->toBe($f[$source]->id);
            } else {
                // Explicit fixture rows determine the expected set; the shared setting legitimately spans both graphs.
                $fk = $f[$source]->$forward()->getForeignKeyName();
                $expected = [];
                foreach ($graphs as $graph) {
                    foreach ($graph as $model) {
                        if ($model instanceof $f[$source] && $model->getAttribute($fk) === $f[$target]->id) {
                            $expected[] = $model->id;
                        }
                    }
                }
                expect($parents[$f[$target]->id]->$inverse->modelKeys())->toEqualCanonicalizing(array_values(array_unique($expected)));
            }
        }
    }
    expect($graphs[0]['return']->originalAllocation->redemptionTransaction->sourceBooking->id)->toBe($graphs[0]['booking']->id);
});

it('completes referral output and filtered legacy Own reward navigation without collapsing other participant postings', function () {
    // Seed an actual pre-amendment Own record, then upgrade without rewriting it.
    DB::setDefaultConnection('pgsql');
    $this->artisan('migrate:rollback', ['--database' => 'pgsql', '--step' => 5, '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    $f = m3Fixture();
    $p = $f['participant'];
    foreach (['registration_state_snapshot' => 'Member', 'member_status_snapshot' => 'Active', 'membership_level_snapshot' => 'Normal',
        'membership_snapshot_at' => '2026-09-27', 'snapshot_qualification_source' => 'rolling', 'own_reward_rate' => 1,
        'own_reward_rule_version' => 'v1', 'own_qualifying_travel_days' => 2, 'own_calculated_suns' => 2, 'own_eligibility_outcome' => 'Eligible'] as $key => $value) {
        $p->$key = $value;
    }
    $p->save();
    $own = m1Save(SunTransaction::class, batch6Own(m4Ids($f)));
    DB::setDefaultConnection('pgsql');
    $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::setDefaultConnection('pgsql_runtime');
    $referral = m1Save(SunTransaction::class, batch6Own(m4Ids($f), ['customer_id' => $f['referrer']->id,
        'transaction_type' => 'referral_travel_reward', 'referral_reward_event_id' => $f['event']->id, 'membership_level_snapshot' => 'VIP']));
    $correction = m4Adjustment($f, ['signed_suns' => -1, 'correction_of_transaction_id' => $own->id,
        'source_booking_id' => $f['booking']->id, 'source_participant_id' => $p->id]);
    expect($referral->load('referralRewardEvent')->referralRewardEvent->id)->toBe($f['event']->id)
        ->and($f['event']->fresh()->load('sunTransaction')->sunTransaction->id)->toBe($referral->id)
        ->and($p->fresh()->load('ownRewardTransaction')->ownRewardTransaction->id)->toBe($own->id)
        ->and($p->fresh()->sunTransactions->modelKeys())->toEqualCanonicalizing([$own->id, $referral->id, $correction->id]);
    $other = m1FixtureWithoutSetting()['participant'];
    $loaded = BookingParticipant::with('ownRewardTransaction')->findMany([$p->id, $other->id])->keyBy('id');
    expect($loaded[$p->id]->ownRewardTransaction->id)->toBe($own->id)->and($loaded[$other->id]->ownRewardTransaction)->toBeNull();
    $f['event']->processing_status = ProcessingStatus::Succeeded;
    $f['event']->settled_at = '2026-10-01';
    $f['event']->save();
});

it('preserves nullable payer execution and ledger provenance without synthetic related records', function () {
    $f = m4Fixture();
    $payment = m1Save(Payment::class, batch6Payment(m4Ids($f), ['payer_customer_id' => null, 'payer_description' => 'Offline payer']));
    expect($payment->payer)->toBeNull()->and($f['refund']->actual_cash_refund_amount)->toBeNull()
        ->and($f['refund']->executed_at)->toBeNull()->and($f['return']->sunTransaction)->toBeNull();
    foreach (['sourceBooking', 'sourceParticipant', 'referralRewardEvent', 'originalRedemption', 'sunReturn', 'correctedTransaction', 'settingVersion'] as $relation) {
        expect($f['credit']->load($relation)->$relation)->toBeNull();
    }
    expect($f['debit']->performedBy)->toBeNull()->and($f['participant']->ownRewardTransaction)->toBeNull();
    $return = m1Save(SunReturn::class, batch6Return(m4Ids($f), ['operation_key' => $f['operation'].':independent', 'cancellation_audit_id' => m1Save(AuditLog::class,
        ['entity_type' => 'BookingParticipant', 'entity_id' => $f['participant']->id, 'action' => 'cancel', 'actor_kind' => 'Operator',
            'performed_by' => $f['operator']->id, 'performed_at' => '2026-09-15', 'reason' => 'Independent Suns decision', 'operation_key' => $f['operation'].':independent'])->id]));
    expect($return->refund)->toBeNull();
    $referral = m3Fixture(false);
    expect($referral['event']->sunTransaction)->toBeNull();
});

it('keeps exact persisted decimal strings and factual dates separate from processing instants', function () {
    $f = m4Fixture(true);
    foreach (['payment', 'refund', 'debit', 'allocation', 'return'] as $key) {
        expect(Str::isUuid($f[$key]->id, 7))->toBeTrue();
    }
    $payment = m1Save(Payment::class, batch6Payment(m4Ids($f), ['amount_received' => '999999999999.99',
        'received_at' => CarbonImmutable::parse('2026-09-13T12:00:00.123456+12:00')->utc(), 'confirmed_at' => '2026-09-14 01:02:03.654321']));
    expect($payment->amount_received)->toBe('999999999999.99')->and($payment->toArray()['amount_received'])->toBe('999999999999.99')
        ->and($payment->toArray()['received_at'])->toBe('2026-09-13T00:00:00.123456Z')
        ->and($payment->toArray()['confirmed_at'])->toBe('2026-09-14T01:02:03.654321Z');
    $refund = $f['refund'];
    $refund->status = ProcessingStatus::Succeeded;
    $refund->actual_cash_refund_amount = '10.00';
    $refund->executed_at = '2026-09-16 01:02:03.123456';
    $refund->execution_reference = 'Explicit external evidence';
    $refund->save();
    expect($refund->refresh()->suggested_cash_refund_amount)->toBe('9.99')->and($refund->confirmed_cash_refund_amount)->toBe('10.00')
        ->and($refund->actual_cash_refund_amount)->toBe('10.00')->and($f['debit']->sun_value_snapshot)->toBe('0.335000')
        ->and($f['debit']->nzd_amount_snapshot)->toBe('1.01')->and($f['debit']->signed_suns)->toBe(-3)
        ->and($f['allocation']->sun_value_snapshot)->toBe('0.335000')->and($f['allocation']->sun_discount_amount)->toBe('1.01')
        ->and($f['allocation']->suns_used)->toBe(3)->and($f['debit']->toArray()['business_date'])->toBe('2026-09-13');
    $returnLedger = m4CompleteReturn($f);
    expect($returnLedger->sun_value_snapshot)->toBe('0.335000')->and($returnLedger->nzd_amount_snapshot)->toBe('0.34')
        ->and($returnLedger->toArray()['business_date'])->toBe('2026-09-16')->and($returnLedger->toArray()['posted_at'])->toBe('2026-09-17T00:00:00.000000Z')
        ->and($f['credit']->posted_at)->toBeInstanceOf(CarbonImmutable::class);
});

it('rejects inconsistent refund composite ownership after ordinary Eloquent association', function () {
    $f = m4Fixture();
    $g = m4Fixture();
    foreach (['payment', 'participant'] as $relation) {
        $refund = new Refund;
        foreach (batch6Refund(m4Ids($f)) as $key => $value) {
            $refund->$key = $value;
        }
        $refund->$relation()->associate($g[$relation]);
        expect($refund->booking_id)->toBe($f['booking']->id);
        batch4Rejects(fn () => $refund->save(), '23503');
    }
});

it('keeps allocations first-class and permits multiple evidenced lines for one debit and participant', function () {
    $f = m4Fixture();
    DB::transaction(function () use ($f) {
        $debit = m1Save(SunTransaction::class, batch6Redemption(m4Ids($f), ['signed_suns' => -6, 'nzd_amount_snapshot' => '2.02']));
        $a = m1Save(SunRedemptionAllocation::class, batch6Allocation(m4Ids($f), ['redemption_transaction_id' => $debit->id]));
        $b = m1Save(SunRedemptionAllocation::class, batch6Allocation(m4Ids($f), ['redemption_transaction_id' => $debit->id]));
        $f['participant']->suns_used_total = 9;
        $f['participant']->sun_discount_amount_total = '3.03';
        $f['participant']->cash_amount = '116.97';
        $f['participant']->save();
        expect($debit->redemptionAllocations->modelKeys())->toEqualCanonicalizing([$a->id, $b->id]);
    });
    expect($f['participant']->fresh()->redemptionAllocations)->toHaveCount(3);
});

it('filters only the eleven approved financial scope predicates', function () {
    $a = m4Fixture();
    $b = m4Fixture();
    m4CompleteReturn($b);
    $b['refund']->status = ProcessingStatus::Succeeded;
    $b['refund']->actual_cash_refund_amount = '10.00';
    $b['refund']->executed_at = '2026-09-16';
    $b['refund']->execution_reference = 'Recorded test execution';
    $b['refund']->save();
    expect(Payment::forBooking($a['booking']->id)->pluck('id')->all())->toBe([$a['payment']->id])
        ->and(Refund::pending()->pluck('id')->all())->toBe([$a['refund']->id])
        ->and(Refund::succeeded()->pluck('id')->all())->toBe([$b['refund']->id])
        ->and(Refund::forPayment($a['payment']->id)->pluck('id')->all())->toBe([$a['refund']->id])
        ->and(SunTransaction::forCustomer($a['customer']->id)->ofType(SunTransactionType::Redemption)->pluck('id')->all())->toBe([$a['debit']->id])
        ->and(SunRedemptionAllocation::forParticipant($a['participant']->id)->pluck('id')->all())->toBe([$a['allocation']->id])
        ->and(SunRedemptionAllocation::forRedemption($b['debit']->id)->pluck('id')->all())->toBe([$b['allocation']->id])
        ->and(SunReturn::pending()->pluck('id')->all())->toBe([$a['return']->id])
        ->and(SunReturn::succeeded()->pluck('id')->all())->toBe([$b['return']->id])
        ->and(SunReturn::forAllocation($a['allocation']->id)->pluck('id')->all())->toBe([$a['return']->id]);
});

it('preserves immutable financial history while allowing explicit execution evidence and audited append corrections', function () {
    $f = m4Fixture();
    foreach (['payment' => 'amount_received', 'debit' => 'signed_suns', 'allocation' => 'suns_used', 'refund' => 'confirmed_cash_refund_amount', 'return' => 'return_suns'] as $key => $field) {
        $f[$key]->$field = 2;
        batch4Rejects(fn () => $f[$key]->save(), '42501');
        batch4Rejects(fn () => $f[$key]->delete(), '42501');
        $f[$key]->refresh();
    }
    $before = $f['credit']->getRawOriginal();
    $correction = m4Adjustment($f, ['signed_suns' => -1, 'correction_of_transaction_id' => $f['credit']->id]);
    expect($correction->correctedTransaction->id)->toBe($f['credit']->id)
        ->and($f['credit']->refresh()->getRawOriginal())->toBe($before);
    $f['refund']->status = ProcessingStatus::Failed;
    $f['refund']->failure_information = 'External outcome unresolved';
    $f['refund']->save();
    $f['return']->status = ProcessingStatus::NeedsReview;
    $f['return']->failure_information = 'Explicit review state';
    $f['return']->save();
    expect($f['refund']->refresh()->status)->toBe(ProcessingStatus::Failed)->and($f['return']->refresh()->status)->toBe(ProcessingStatus::NeedsReview);
});

it('requires a paired return posting at actual commit and does not post it automatically', function () {
    $f = m4Fixture();
    $saved = false;
    try {
        DB::transaction(function () use ($f, &$saved) {
            $f['return']->status = ProcessingStatus::Succeeded;
            $f['return']->executed_at = '2026-09-17';
            $saved = $f['return']->save();
        });
        $this->fail('Unpaired return committed.');
    } catch (PDOException $exception) {
        expect($exception->errorInfo[0])->toBe('23514');
    }
    expect($saved)->toBeTrue()->and($f['return']->refresh()->status)->toBe(ProcessingStatus::Pending)
        ->and($f['return']->sunTransaction)->toBeNull();
});

it('persists explicit decisions without balance accessors automatic redemption or provider calls', function () {
    $f = m4Fixture();
    $before = $f['customer']->refresh()->getRawOriginal();
    $counts = [SunTransaction::count(), SunReturn::count(), SunRedemptionAllocation::count()];
    $f['refund']->status = ProcessingStatus::Processing;
    $f['refund']->save();
    expect($f['refund']->refresh()->actual_cash_refund_amount)->toBeNull()->and($f['refund']->executed_at)->toBeNull()
        ->and([SunTransaction::count(), SunReturn::count(), SunRedemptionAllocation::count()])->toBe($counts)
        ->and($f['customer']->refresh()->getRawOriginal())->toBe($before)
        ->and($f['payment']->getAttributes())->not->toHaveKey('status');
    foreach ([Customer::class, Payment::class, Refund::class, SunTransaction::class, SunReturn::class, SunRedemptionAllocation::class] as $class) {
        foreach (['getSunBalanceAttribute', 'getWalletBalanceAttribute', 'getAvailableSunsAttribute', 'currentBalance', 'calculateRewardRate', 'currentVip', 'issueRewards', 'redeem', 'approveRefund', 'reconcilePayment'] as $method) {
            expect(method_exists($class, $method))->toBeFalse();
        }
    }
});

it('matches the ledger type enum to the existing PostgreSQL vocabulary', function () {
    $definition = DB::selectOne("SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conrelid='sun_transactions'::regclass AND conname='ck_sun_transactions_source_matrix'")->definition;
    preg_match_all("/'([^']+)'::text/", $definition, $values);
    expect($values[1])->toBe(array_map(fn ($case) => $case->value, SunTransactionType::cases()));
});
