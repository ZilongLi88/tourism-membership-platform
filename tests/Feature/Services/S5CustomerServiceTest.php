<?php

use App\Enums\AuditActorKind;
use App\Services\CustomerService;
use App\Services\GuestMatchingService;
use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use App\Support\Customers\RegistrationPhoneProof;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SystemClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses()->group('services', 's5-customer');

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S5 requires isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1']);
    $this->service = app(CustomerService::class);
});

function s5cOperation(?string $key = null, ?ActorContext $actor = null): OperationContext
{
    return new OperationContext($key ?? (string) Str::uuid(), $actor ?? new ActorContext(AuditActorKind::System), 'customer-registration-v2', new JsonObject((object) []), new SystemClock);
}

function s5cIdentity(?RegistrationData $data = null): RegistrationIdentity
{
    // A trusted completed no-existing-identity review, not a public candidate search result.
    return new RegistrationIdentity((string) Str::uuid(), $data ?? new RegistrationData('  Jane Smith  ', '0211234567', '1958-12-04'),
        'completed-identity-review/'.Str::uuid(), CarbonImmutable::now()->addMinutes(20));
}

function s5cProof(RegistrationIdentity $identity, string $state = 'verified'): RegistrationPhoneProof
{
    $id = (string) Str::uuid();
    DB::table('phone_otp_challenges')->insert([
        'id' => $id, 'purpose' => 'registration', 'customer_id' => $identity->customerId, 'intent_id' => $identity->intentId,
        'phone_e164' => $identity->data->phone, 'context_digest' => $identity->contextDigest(),
        'session_binding_digest' => str_repeat('b', 64), 'code_mac' => str_repeat('c', 64), 'key_id' => 'test-v1',
        'attempt_limit' => 5, 'created_at' => now()->subMinutes(2),
        'expires_at' => $state === 'expired' ? now()->subMinute() : now()->addMinutes(5),
    ]);
    if (in_array($state, ['verified', 'consumed', 'invalidated'], true)) {
        DB::table('phone_otp_challenges')->where('id', $id)->update(['sent_at' => DB::raw('clock_timestamp()')]);
        DB::table('phone_otp_challenges')->where('id', $id)->update(['attempt_count' => 1, 'verified_at' => DB::raw('clock_timestamp()')]);
        if ($state !== 'verified') {
            DB::table('phone_otp_challenges')->where('id', $id)->update([$state.'_at' => DB::raw('clock_timestamp()')]);
        }
    }

    return new RegistrationPhoneProof($id, str_repeat('b', 64));
}

function s5cEnroll(): stdClass
{
    $identity = s5cIdentity();

    return app(CustomerService::class)->registerNew(s5cOperation(), $identity, s5cProof($identity), 'secure-password');
}

function s5cProfileOperation(stdClass $receipt, ?string $key = null): OperationContext
{
    return s5cOperation($key, new ActorContext(AuditActorKind::System, initiatingCustomerId: $receipt->customer_id, initiatingAccountId: $receipt->auth_account_id));
}

function s5cGuest(): array
{
    $id = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $id, 'display_name' => 'Jane Smith', 'phone' => '+64211234567']);
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Identity reviewer', 'role_reference' => 'Admin']);
    $actor = new ActorContext(AuditActorKind::Operator, $operator);
    $identity = app(GuestMatchingService::class)->approveRegistration(s5cOperation(actor: $actor), $id, (string) Str::uuid(),
        new RegistrationData('Jane Smith', '0211234567', '1958-12-04'), 'Completed same-person identity review');

    return [$id, $identity, s5cProof($identity), $operator];
}

it('registers an email-less Active Customer with canonical phone and hashed separate account atomically', function () {
    $identity = s5cIdentity();
    $proof = s5cProof($identity);
    $receipt = $this->service->registerNew(s5cOperation(), $identity, $proof, 'secure-password');
    $customer = DB::table('customers')->first();
    $account = DB::table('auth_accounts')->first();
    expect($customer->id)->toBe($receipt->customer_id)->and($customer->display_name)->toBe('Jane Smith')
        ->and($customer->phone)->toBe('+64211234567')->and($customer->date_of_birth)->toBe('1958-12-04')
        ->and($customer->email)->toBeNull()->and($customer->home_address)->toBeNull()
        ->and($customer->member_status)->toBe('Active')->and($customer->phone_verified_at)->not->toBeNull()
        ->and($account->customer_id)->toBe($customer->id)->and($account->operator_id)->toBeNull()
        ->and($account->email)->toBeNull()->and($account->email_verified_at)->toBeNull()
        ->and(Hash::check('secure-password', $account->password))->toBeTrue()
        ->and(DB::table('phone_otp_challenges')->value('consumed_at'))->not->toBeNull()
        ->and(DB::table('membership_history')->value('new_level'))->toBe('Normal')
        ->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('bookings')->count())->toBe(0)
        ->and(DB::table('referral_relationships')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(1);
    $evidence = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('notifications')->get());
    expect($evidence)->not->toContain('secure-password', $account->password, $proof->sessionDigest);
});

it('rejects missing or invalid required registration data', function (string $field, string $value) {
    $data = ['name' => 'Jane', 'phone' => '0211234567', 'dateOfBirth' => '1958-12-04'];
    $data[$field] = $value;
    expect(fn () => new RegistrationData(...$data))->toThrow(InvalidArgumentException::class);
    expect(DB::table('customers')->count())->toBe(0);
})->with([['name', ' '], ['phone', ''], ['dateOfBirth', ''], ['dateOfBirth', '1958-02-30'], ['phone', '+61412345678']]);

it('rejects absent or hashed password without consumption', function (string $password) {
    $identity = s5cIdentity();
    $proof = s5cProof($identity);
    expect(fn () => $this->service->registerNew(s5cOperation(), $identity, $proof, $password))->toThrow(InvalidArgumentException::class);
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
})->with(['', ' ', '$2y$04$abcdefghijklmnopqrstuuEeEeEeEeEeEeEeEeEeEeEeEeEeEeEeE']);

it('refuses unusable OTP proofs without domain side effects', function (string $state) {
    $identity = s5cIdentity();
    $proof = s5cProof($identity, $state);
    expect(fn () => $this->service->registerNew(s5cOperation(), $identity, $proof, 'secure-password'))->toThrow(ApplicationError::class);
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('auth_accounts')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
})->with(['unverified', 'expired', 'consumed', 'invalidated']);

it('binds proof to canonical identity phone intent and enrollment session', function (string $mismatch) {
    $identity = s5cIdentity();
    $proof = s5cProof($identity);
    if ($mismatch === 'session') {
        $proof = new RegistrationPhoneProof($proof->challengeId, str_repeat('d', 64));
    } else {
        $identity = new RegistrationIdentity($mismatch === 'intent' ? (string) Str::uuid() : $identity->intentId,
            $mismatch === 'phone' ? new RegistrationData('Jane Smith', '0221234567', '1958-12-04') : new RegistrationData('Jane Changed', '0211234567', '1958-12-04'),
            $identity->evidenceReference, $identity->expiresAt);
    }
    expect(fn () => $this->service->registerNew(s5cOperation(), $identity, $proof, 'secure-password'))->toThrow(ApplicationError::class);
    expect(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
})->with(['session', 'intent', 'phone', 'name']);

it('replays the same enrollment but refuses conflicting input credentials and reuse of consumed proof', function () {
    $identity = s5cIdentity();
    $proof = s5cProof($identity);
    $op = s5cOperation();
    $one = $this->service->registerNew($op, $identity, $proof, 'secure-password');
    $before = DB::table('audit_logs')->count();
    expect($this->service->registerNew($op, $identity, $proof, 'secure-password'))->toEqual($one);
    expect(fn () => $this->service->registerNew($op, $identity, $proof, 'different-password'))->toThrow(ApplicationError::class);
    expect(fn () => $this->service->registerNew(s5cOperation(), $identity, $proof, 'secure-password'))->toThrow(ApplicationError::class);
    $other = s5cIdentity(new RegistrationData('Other person', '0211234567', '1958-12-04'));
    expect(fn () => $this->service->registerNew($op, $other, s5cProof($other), 'secure-password'))->toThrow(ApplicationError::class);
    expect(DB::table('customers')->count())->toBe(1)->and(DB::table('auth_accounts')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe($before);
});

it('allows distinct verified people with shared phone and duplicate name and DOB', function () {
    $one = s5cEnroll();
    $two = s5cEnroll();
    expect($two->customer_id)->not->toBe($one->customer_id)->and(DB::table('customers')->where('phone', '+64211234567')->count())->toBe(2);
});

it('upgrades the original Guest and preserves factual history without retroactive rewards', function () {
    [$id, $identity, $proof, $operator] = s5cGuest();
    $fact = (string) Str::uuid();
    DB::table('travel_day_facts')->insert(['id' => $fact, 'customer_id' => $id, 'travel_date' => '2025-01-01',
        'source_type' => 'historical_import', 'imported_at' => now(), 'evidence_note' => 'Verified legacy attendance', 'source_reference' => 'legacy-evidence', 'source_key' => 'legacy-day',
        'verified_by' => $operator, 'verified_at' => now(), 'validity_status' => 'Valid']);
    $tour = (string) Str::uuid();
    $departure = (string) Str::uuid();
    $booking = (string) Str::uuid();
    $participant = (string) Str::uuid();
    DB::table('tours')->insert(['id' => $tour, 'title' => 'Historical guest trip']);
    DB::table('departures')->insert(['id' => $departure, 'tour_id' => $tour, 'status' => 'Draft', 'starts_at' => '2025-01-01 00:00:00+13', 'ends_at' => '2025-01-01 12:00:00+13', 'start_date' => '2025-01-01', 'end_date' => '2025-01-01']);
    DB::table('bookings')->insert(['id' => $booking, 'departure_id' => $departure, 'booker_customer_id' => $id, 'status' => 'Pending']);
    DB::table('booking_participants')->insert(['id' => $participant, 'booking_id' => $booking, 'customer_id' => $id,
        'participant_identity_snapshot' => 'Guest', 'travel_status' => 'Booked', 'status_recorded_at' => now(),
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '0.00', 'cash_amount' => '100.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => now(), 'currency' => 'NZD']);
    $bookingBefore = DB::table('bookings')->where('id', $booking)->first();
    $participantBefore = DB::table('booking_participants')->where('id', $participant)->first();
    $before = DB::table('travel_day_facts')->where('id', $fact)->first();
    $op = s5cOperation();
    $result = $this->service->registerVerifiedGuest($op, $identity, $proof, 'secure-password');
    expect($result->customer_id)->toBe($id)->and(DB::table('customers')->count())->toBe(1)
        ->and(DB::table('customers')->value('date_of_birth'))->toBe('1958-12-04')
        ->and(DB::table('customers')->value('member_status'))->toBe('Active')
        ->and(DB::table('customers')->value('phone_verified_at'))->not->toBeNull()
        ->and(DB::table('travel_day_facts')->where('id', $fact)->first())->toEqual($before)
        ->and(DB::table('bookings')->where('id', $booking)->first())->toEqual($bookingBefore)
        ->and(DB::table('booking_participants')->where('id', $participant)->first())->toEqual($participantBefore)
        ->and(DB::table('sun_transactions')->count())->toBe(0);
    expect($this->service->registerVerifiedGuest($op, $identity, $proof, 'secure-password'))->toEqual($result);
    expect(DB::table('auth_accounts')->count())->toBe(1);
});

it('refuses unsupported or expired Guest identity evidence', function (string $case) {
    [$id, $identity, $proof] = s5cGuest();
    $bad = new RegistrationIdentity($identity->intentId, $identity->data, $identity->evidenceReference,
        $case === 'expired' ? now()->subMinute()->toImmutable() : $identity->expiresAt, $id,
        $case === 'unknown' ? (string) Str::uuid() : $identity->guestApprovalId, $identity->expectedReferralId);
    expect(fn () => $this->service->registerVerifiedGuest(s5cOperation(), $bad, $proof, 'secure-password'))->toThrow(ApplicationError::class);
    expect(DB::table('customers')->value('registered_at'))->toBeNull()->and(DB::table('auth_accounts')->count())->toBe(0);
})->with(['expired', 'unknown']);

it('edits optional profile fields and removes them without touching login email or status', function () {
    $receipt = s5cEnroll();
    $op = s5cProfileOperation($receipt);
    $changes = ['email' => 'Optional@Example.test', 'home_address' => 'Optional home'];
    $result = $this->service->updateProfile($op, $receipt->customer_id, $changes);
    expect($this->service->updateProfile($op, $receipt->customer_id, $changes))->toEqual($result);
    expect(fn () => $this->service->updateProfile($op, $receipt->customer_id, ['email' => null]))->toThrow(ApplicationError::class);
    $this->service->updateProfile(s5cProfileOperation($receipt), $receipt->customer_id, ['email' => null, 'home_address' => null]);
    expect(DB::table('customers')->value('email'))->toBeNull()->and(DB::table('customers')->value('home_address'))->toBeNull()
        ->and(DB::table('auth_accounts')->value('email'))->toBeNull()->and(DB::table('customers')->value('member_status'))->toBe('Active');
});

it('requires current credentials for identity edits and leaves a changed phone unverified', function () {
    $receipt = s5cEnroll();
    $history = DB::table('membership_history')->get()->all();
    $changes = ['name' => 'Jane Updated', 'date_of_birth' => '1958-12-05', 'phone' => '0221234567'];
    $op = s5cProfileOperation($receipt);
    expect(fn () => $this->service->updateProfile($op, $receipt->customer_id, $changes))->toThrow(ApplicationError::class);
    expect(fn () => $this->service->updateProfile($op, $receipt->customer_id, $changes, 'wrong-password'))->toThrow(ApplicationError::class);
    $result = $this->service->updateProfile($op, $receipt->customer_id, $changes, 'secure-password');
    expect(DB::table('customers')->value('phone'))->toBe('+64221234567')->and(DB::table('customers')->value('phone_verified_at'))->toBeNull()
        ->and(DB::table('customers')->value('member_status'))->toBe('Active')->and(DB::table('membership_history')->get()->all())->toEqual($history);
    expect($this->service->updateProfile($op, $receipt->customer_id, $changes, 'secure-password'))->toEqual($result);
    expect(DB::table('audit_logs')->where('action', 'customer_identity_changed')->count())->toBe(1);
});

it('refuses profile mutation without resolved enabled Customer ownership', function (string $case) {
    $receipt = s5cEnroll();
    $op = s5cProfileOperation($receipt);
    if ($case === 'disabled') {
        DB::table('auth_accounts')->where('id', $receipt->auth_account_id)->update(['disabled_at' => now()]);
    } else {
        $op = s5cOperation();
    }
    expect(fn () => $this->service->updateProfile($op, $receipt->customer_id, ['email' => 'x@example.test']))->toThrow(ApplicationError::class);
})->with(['disabled', 'unresolved']);

it('rejects profile fields outside the contract and clearing required values', function (array $changes) {
    $receipt = s5cEnroll();
    expect(fn () => $this->service->updateProfile(s5cProfileOperation($receipt), $receipt->customer_id, $changes))->toThrow(InvalidArgumentException::class);
})->with([[['member_status' => 'Inactive']], [['password' => 'new-password']], [['phone' => null]], [['name' => ' ']], [['date_of_birth' => null]]]);

it('rolls back domain audit outbox and proof consumption on failure for each operation', function (string $operation) {
    $receipt = null;
    if ($operation === 'guest') {
        [$id, $identity, $proof] = s5cGuest();
    } elseif ($operation === 'new') {
        $identity = s5cIdentity();
        $proof = s5cProof($identity);
    } else {
        $receipt = s5cEnroll();
    }
    $tables = ['customers', 'auth_accounts', 'audit_logs', 'notifications', 'membership_history', 'phone_otp_challenges'];
    $before = [];
    foreach ($tables as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->all();
    }
    $fail = true;
    DB::listen(function ($query) use (&$fail) {
        if ($fail && str_starts_with($query->sql, 'insert into "notifications"')) {
            throw new RuntimeException('Injected outbox failure');
        }
    });
    try {
        expect(function () use ($operation, $receipt, &$identity, &$proof) {
            match ($operation) {
                'new' => $this->service->registerNew(s5cOperation(), $identity, $proof, 'secure-password'),
                'guest' => $this->service->registerVerifiedGuest(s5cOperation(), $identity, $proof, 'secure-password'),
                'profile' => $this->service->updateProfile(s5cProfileOperation($receipt), $receipt->customer_id, ['phone' => '0221234567'], 'secure-password'),
            };
        })->toThrow(RuntimeException::class, 'Injected outbox failure');
    } finally {
        $fail = false;
    }
    foreach ($tables as $table) {
        expect(DB::table($table)->orderBy('id')->get()->all())->toEqual($before[$table]);
    }
})->with(['new', 'guest', 'profile']);

it('invalidates outstanding phone proofs while preserving old audit evidence on profile phone change', function () {
    $receipt = s5cEnroll();
    $id = (string) Str::uuid();
    DB::table('phone_otp_challenges')->insert(['id' => $id, 'customer_id' => $receipt->customer_id,
        'auth_account_id' => $receipt->auth_account_id, 'purpose' => 'phone_change', 'intent_id' => (string) Str::uuid(),
        'phone_e164' => '+64211234567', 'context_digest' => str_repeat('a', 64), 'session_binding_digest' => str_repeat('b', 64),
        'code_mac' => str_repeat('c', 64), 'key_id' => 'test-v1', 'attempt_limit' => 5, 'created_at' => DB::raw('clock_timestamp()'), 'expires_at' => now()->addMinutes(5)]);
    $audit = DB::table('audit_logs')->orderBy('id')->get()->keyBy('id');
    $this->service->updateProfile(s5cProfileOperation($receipt), $receipt->customer_id, ['phone' => '0221234567'], 'secure-password');
    expect(DB::table('phone_otp_challenges')->where('id', $id)->value('invalidated_at'))->not->toBeNull();
    foreach ($audit as $id => $record) {
        expect(DB::table('audit_logs')->where('id', $id)->first())->toEqual($record);
    }
});

it('refuses concurrent identity mutation while another connection holds the Customer lock', function () {
    $receipt = s5cEnroll();
    config(['database.connections.s5_competitor' => config('database.connections.pgsql_runtime')]);
    $other = DB::connection('s5_competitor');
    $other->beginTransaction();
    $other->table('customers')->where('id', $receipt->customer_id)->lockForUpdate()->first();
    DB::statement("SET lock_timeout = '100ms'");
    try {
        expect(fn () => $this->service->updateProfile(s5cProfileOperation($receipt), $receipt->customer_id, ['email' => 'new@example.test']))
            ->toThrow(QueryException::class);
        expect(DB::table('customers')->where('id', $receipt->customer_id)->value('email'))->toBeNull();
    } finally {
        DB::statement('SET lock_timeout = 0');
        $other->rollBack();
        DB::purge('s5_competitor');
    }
    $this->service->updateProfile(s5cProfileOperation($receipt), $receipt->customer_id, ['email' => 'new@example.test']);
    expect(DB::table('customers')->value('email'))->toBe('new@example.test');
});

it('preserves old Guest approvals as a distinct contract and refuses known identity replacement', function () {
    [$id, $identity, $proof, $operator] = s5cGuest();
    $actor = new ActorContext(AuditActorKind::Operator, $operator);
    expect(fn () => app(GuestMatchingService::class)->approveRegistration(s5cOperation(actor: $actor), $id, (string) Str::uuid(),
        new RegistrationData('Jane', '0221234567', '1958-12-04'), 'Review'))->toThrow(ApplicationError::class);
    $old = app(GuestMatchingService::class)->approveLink(s5cOperation(actor: $actor), $id, 'old@example.test', 'Old email identity review');
    expect($old)->toBeString();
    $oldId = DB::table('audit_logs')->where('action', 'guest-link.approved')->value('id');
    $bad = new RegistrationIdentity($identity->intentId, $identity->data, $identity->evidenceReference, $identity->expiresAt, $id, $oldId);
    expect(fn () => $this->service->registerVerifiedGuest(s5cOperation(), $bad, $proof, 'secure-password'))->toThrow(ApplicationError::class);
});

it('does not create nested transaction ownership or accept secret-bearing auxiliary commands', function () {
    $identity = s5cIdentity();
    $proof = s5cProof($identity);
    DB::beginTransaction();
    try {
        expect(fn () => $this->service->registerNew(s5cOperation(), $identity, $proof, 'secure-password'))->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }
    $op = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::System), 'v2', new JsonObject((object) ['otp_code' => '12345678']), new SystemClock);
    expect(fn () => $this->service->registerNew($op, $identity, $proof, 'secure-password'))->toThrow(InvalidArgumentException::class);
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
});

it('refuses an already claimed Guest instead of overwriting its existing or disabled credentials', function () {
    [$id, $identity, $proof] = s5cGuest();
    $account = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $account, 'customer_id' => $id, 'password' => Hash::make('original-password'), 'disabled_at' => now()]);
    $before = DB::table('auth_accounts')->where('id', $account)->first();
    expect(fn () => $this->service->registerVerifiedGuest(s5cOperation(), $identity, $proof, 'secure-password'))->toThrow(ApplicationError::class);
    expect(DB::table('auth_accounts')->where('id', $account)->first())->toEqual($before)
        ->and(DB::table('phone_otp_challenges')->value('consumed_at'))->toBeNull();
});

it('does not reuse a completed registration intent with a new challenge and operation key', function () {
    $identity = s5cIdentity();
    $this->service->registerNew(s5cOperation(), $identity, s5cProof($identity), 'secure-password');
    $replacement = s5cProof($identity);
    expect(fn () => $this->service->registerNew(s5cOperation(), $identity, $replacement, 'secure-password'))->toThrow(ApplicationError::class);
    expect(DB::table('customers')->count())->toBe(1)->and(DB::table('auth_accounts')->count())->toBe(1)
        ->and(DB::table('phone_otp_challenges')->where('id', $replacement->challengeId)->value('consumed_at'))->toBeNull();
});
