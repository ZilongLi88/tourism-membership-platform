<?php

use App\Console\Commands\RetrieveLocalRegistrationOtp;
use App\Enums\AuditActorKind;
use App\Support\Application\Registration\LocalOtpChallenges;
use App\Support\Application\Registration\LocalRegistrationOtpCapture;
use App\Support\Authentication\ProofConsumption;
use App\Support\Authentication\ProofSecrets;
use App\Support\Services\ActorContext;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SystemClock;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    // New in-memory database and private temp directory only; no existing fixtures.
    config(['database.connections.otp_capture_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'registration.enabled' => true, 'registration.delivery' => 'fake',
        'registration.local_capture.enabled' => true, 'registration.local_capture.phones' => ['+64211234567'],
        'authentication-proofs.key_id' => 'isolated-test']);
    DB::setDefaultConnection('otp_capture_test');
    DB::connection()->getPdo()->sqliteCreateFunction('clock_timestamp', fn () => now()->utc()->format('Y-m-d H:i:s'));
    DB::connection()->getSchemaBuilder()->create('phone_otp_challenges', function (Blueprint $table) {
        $table->string('id')->primary();
        foreach (['purpose', 'intent_id', 'phone_e164', 'key_id', 'context_digest', 'code_mac', 'session_binding_digest'] as $column) {
            $table->string($column);
        }
        foreach (['created_at', 'expires_at', 'sent_at', 'verified_at', 'invalidated_at', 'consumed_at', 'customer_id', 'auth_account_id'] as $column) {
            $table->string($column)->nullable();
        }
        $table->integer('attempt_count');
        $table->integer('attempt_limit');
    });
    $this->oldStorage = app()->storagePath();
    $this->storage = realpath(sys_get_temp_dir()).'/otp-capture-'.Str::uuid();
    app()->useStoragePath($this->storage);
    app()->instance('env', 'local');
    $this->secrets = new ProofSecrets(bin2hex(random_bytes(32)));
    app()->instance(ProofSecrets::class, $this->secrets);
    $this->capture = app(LocalRegistrationOtpCapture::class);
    $this->id = (string) Str::uuid();
    $this->code = $this->secrets->code();
    $this->row = ['id' => $this->id, 'purpose' => 'registration', 'intent_id' => (string) Str::uuid(),
        'phone_e164' => '+64211234567', 'key_id' => 'isolated-test', 'context_digest' => 'fictional-context',
        'session_binding_digest' => 'fictional-session',
        'code_mac' => $this->secrets->mac($this->code, $this->id, 'registration', '+64211234567', 'fictional-context'),
        'created_at' => now()->utc()->format('Y-m-d H:i:s'), 'expires_at' => now()->utc()->addMinutes(5)->format('Y-m-d H:i:s'),
        'sent_at' => now()->utc()->format('Y-m-d H:i:s'), 'attempt_count' => 0, 'attempt_limit' => 5];
    DB::table('phone_otp_challenges')->insert($this->row);
});

afterEach(function () {
    File::deleteDirectory($this->storage);
    app()->useStoragePath($this->oldStorage);
    DB::purge('otp_capture_test');
    $this->travelBack();
});

it('never captures or retrieves outside local even with all flags enabled', function (string $env) {
    app()->instance('env', $env);
    $this->capture->capture($this->id, '+64211234567', $this->code);
    expect(is_dir($this->storage))->toBeFalse();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
})->with(['testing', 'staging', 'production']);

it('requires every opt-in gate and exact allowlisting', function (string $setting, mixed $value) {
    config([$setting => $value]);
    $this->capture->capture($this->id, '+64211234567', $this->code);
    expect(is_dir($this->storage))->toBeFalse();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
})->with([
    ['registration.local_capture.enabled', false], ['registration.enabled', false],
    ['registration.delivery', 'disabled'], ['registration.local_capture.phones', []],
]);

it('encrypts privately, retrieves once and does not verify or mutate the proof', function () {
    $before = DB::table('phone_otp_challenges')->first();
    $this->capture->capture($this->id, '+64211234567', $this->code);
    $path = $this->storage.'/app/private/local-registration-otp/'.$this->id.'.capture';
    expect(str_contains(file_get_contents($path), $this->code))->toBeFalse();
    expect(fileperms($path) & 0777)->toBe(0600);
    expect(fileperms(dirname($path)) & 0777)->toBe(0700);
    $retrieved = $this->capture->retrieve($this->id, '+64211234567', true);
    expect(hash_equals($this->code, $retrieved))->toBeTrue();
    expect(DB::table('phone_otp_challenges')->first())->toEqual($before);
    expect(is_file($path))->toBeFalse();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
});

it('refuses exhausted, invalidated, consumed, verified, unsent, expired and wrong-key challenges', function (string $column, mixed $value) {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    DB::table('phone_otp_challenges')->update([$column => $value]);
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
})->with([
    ['attempt_count', 5], ['invalidated_at', '2000-01-01'], ['consumed_at', '2000-01-01'],
    ['verified_at', '2000-01-01'], ['sent_at', null], ['expires_at', '2000-01-01'], ['key_id', 'other'],
]);

it('refuses a superseded challenge even if its invalidation flag is missing', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    DB::table('phone_otp_challenges')->insert(array_replace($this->row, ['id' => (string) Str::uuid(), 'created_at' => now()->utc()->addSecond()->format('Y-m-d H:i:s')]));
    expect(app(LocalOtpChallenges::class)->active($this->id))->toBeNull();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
});

it('expires encrypted captures independently and refuses tampering', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    DB::table('phone_otp_challenges')->update(['expires_at' => now()->utc()->addHour()->format('Y-m-d H:i:s')]);
    $this->travel(301)->seconds();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
    expect(glob($this->storage.'/app/private/local-registration-otp/*.capture'))->toBe([]);
});

it('requires explicit authorization and refuses unsafe files', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', false))->toThrow(RuntimeException::class);
    $path = $this->storage.'/app/private/local-registration-otp/'.$this->id.'.capture';
    chmod($path, 0644);
    clearstatcache();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
});

it('refuses corrupted encrypted captures', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    file_put_contents($this->storage.'/app/private/local-registration-otp/'.$this->id.'.capture', 'not-an-encrypted-message');
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
});

it('requires interactive terminal authorization and defaults to no', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    $command = new class extends RetrieveLocalRegistrationOtp
    {
        protected function terminal(): bool
        {
            return true;
        }
    };
    $command->setLaravel(app());
    $tester = new CommandTester($command);
    $tester->setInputs(['0211234567', 'no']);
    expect($tester->execute([], ['interactive' => true]))->toBe(1);
    expect(str_contains($tester->getDisplay(), $this->code))->toBeFalse();
    expect($tester->execute([], ['interactive' => false]))->toBe(1);
});

it('refuses wrong destination, tampered bindings and insecure capture directories', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    expect(fn () => $this->capture->retrieve($this->id, '+61412345678', true))->toThrow(RuntimeException::class);
    DB::table('phone_otp_challenges')->update(['context_digest' => 'changed-context']);
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
    chmod($this->storage.'/app/private/local-registration-otp', 0755);
    clearstatcache();
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
});

it('refuses symlinked capture files', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    $path = $this->storage.'/app/private/local-registration-otp/'.$this->id.'.capture';
    rename($path, $path.'.original');
    symlink($path.'.original', $path);
    expect(fn () => $this->capture->retrieve($this->id, '+64211234567', true))->toThrow(RuntimeException::class);
});

it('reveals only after terminal confirmation and exact challenge designation', function () {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    $command = new class extends RetrieveLocalRegistrationOtp
    {
        protected function terminal(): bool
        {
            return true;
        }
    };
    $command->setLaravel(app());
    $tester = new CommandTester($command);
    $tester->setInputs(['0211234567', 'yes', 'wrong-challenge']);
    expect($tester->execute([], ['interactive' => true]))->toBe(1);
    expect(str_contains($tester->getDisplay(), $this->code))->toBeFalse();
    $tester->setInputs(['0211234567', 'yes', $this->id]);
    expect($tester->execute([], ['interactive' => true]))->toBe(0);
    // Never include the fictional code in an assertion failure message.
    expect(str_contains($tester->getDisplay(), $this->code))->toBeTrue();
});

it('leaves the existing verifier responsible for bindings, attempts, expiry and successful verification', function (string $mode, bool $expected, int $attempts) {
    $this->capture->capture($this->id, '+64211234567', $this->code);
    $code = $this->capture->retrieve($this->id, '+64211234567', true);
    $changes = match ($mode) {
        'expired' => ['expires_at' => '2000-01-01'],
        'invalidated' => ['invalidated_at' => '2000-01-01'],
        'exhausted' => ['attempt_count' => 5],
        'unsent' => ['sent_at' => null],
        default => [],
    };
    if ($changes !== []) {
        DB::table('phone_otp_challenges')->update($changes);
    }
    // Exercise the real verifier, with only PostgreSQL transaction plumbing replaced.
    // All row reads/writes remain confined to the fresh in-memory SQLite database.
    $memory = DB::connection();
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('transactionLevel')->andReturnUsing(fn () => $memory->transactionLevel());
    $connection->shouldReceive('transaction')->andReturnUsing(fn ($work) => $memory->transaction($work));
    $connection->shouldReceive('statement')->with('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')->andReturn(true);
    $connection->shouldReceive('selectOne')->with('SELECT pg_current_xact_id()::text AS id')->andReturn((object) ['id' => 'isolated-transaction']);
    $connection->shouldReceive('table')->with('phone_otp_challenges')->andReturnUsing(fn () => $memory->table('phone_otp_challenges'));
    $connection->shouldReceive('raw')->with('clock_timestamp()')->andReturnUsing(fn () => $memory->raw('clock_timestamp()'));
    $verifier = new ProofConsumption($connection, $this->secrets, 'isolated-test');
    $operation = new OperationContext('fictional-operation', new ActorContext(AuditActorKind::System), 'test', new JsonObject((object) []), new SystemClock);
    $submitted = $mode === 'wrong' ? 'not-an-otp' : $code;
    $session = $mode === 'wrong-session' ? 'other-session' : 'fictional-session';
    expect($verifier->verifyOtp($operation, $this->id, 'registration', 'fictional-context', $session, $submitted))->toBe($expected);
    $row = DB::table('phone_otp_challenges')->first();
    expect($row->attempt_count)->toBe($attempts);
    expect($row->verified_at !== null)->toBe($expected);
})->with([
    ['valid', true, 1], ['wrong', false, 1], ['wrong-session', false, 0],
    ['expired', false, 0], ['invalidated', false, 0], ['exhausted', false, 5], ['unsent', false, 0],
]);
