<?php

use App\Console\Commands\BootstrapLocalAdmin;
use App\Enums\AuditActorKind;
use App\Support\Services\ActorContext;
use App\Support\Services\ServiceAccess;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Test-only adapter: production command never permits the automated-test database.
class IsolatedLocalAdminBootstrap extends BootstrapLocalAdmin
{
    protected function assertTarget(Connection $db): void
    {
        if ($db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
            throw new RuntimeException('Isolated test database required.');
        }
    }
}

beforeEach(function () {
    if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'tourism_platform_test') {
        throw new RuntimeException('Testing environment and database required before connection.');
    }
    DB::setDefaultConnection('pgsql');
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Unexpected connected database.');
    }
    // Connection-private fixtures preserve every existing public record. No migrations/reset.
    foreach (['operators', 'auth_accounts', 'audit_logs'] as $table) {
        DB::statement("CREATE TEMP TABLE {$table} (LIKE public.{$table} INCLUDING ALL)");
    }
    $this->app->instance('env', 'local');
    $this->app->make(Kernel::class)->registerCommand(new IsolatedLocalAdminBootstrap);
});
afterEach(function () {
    foreach (['audit_logs', 'auth_accounts', 'operators'] as $table) {
        DB::statement("DROP TABLE IF EXISTS pg_temp.{$table}");
    }
});

function bootstrapQuestions($test, string $password = 'Synthetic-local-only-987!', ?string $confirmation = null)
{
    return $test->artisan('local:bootstrap-admin')
        ->expectsConfirmation('Authorize first-Admin bootstrap in local tourism_platform_dev?', 'yes')
        ->expectsQuestion('Operator display name', 'Local demonstration')
        ->expectsQuestion('Verified Operator email', 'DEMO@example.test')
        ->expectsQuestion('Non-secret email-control verification reference', 'local-attestation-001')
        ->expectsConfirmation('Have you independently verified control of this email and authorized this Operator as Admin?', 'yes')
        ->expectsQuestion('New password (at least 12 characters, at most 72 bytes)', $password)
        ->expectsQuestion('Confirm password', $confirmation ?? $password);
}

it('atomically provisions one eligible linked Admin with hashed credentials and nonsecret System audit', function () {
    bootstrapQuestions($this)->assertSuccessful();
    expect(DB::table('operators')->count())->toBe(1)->and(DB::table('auth_accounts')->count())->toBe(1);
    $account = DB::table('auth_accounts')->sole();
    expect($account->email)->toBe('demo@example.test')->and($account->customer_id)->toBeNull()
        ->and($account->disabled_at)->toBeNull()->and($account->email_verified_at)->not->toBeNull()
        ->and(Hash::check('Synthetic-local-only-987!', $account->password))->toBeTrue();
    expect(app(ServiceAccess::class)->admin(DB::connection(), new ActorContext(AuditActorKind::Operator,
        operatorId: $account->operator_id, initiatingAccountId: $account->id)))->toBe($account->operator_id);
    $audits = DB::table('audit_logs')->get();
    expect($audits)->toHaveCount(2)->and($audits->pluck('entity_type')->sort()->values()->all())->toBe(['AuthAccount', 'Operator'])
        ->and($audits->pluck('operation_key')->unique())->toHaveCount(1);
    foreach ($audits as $audit) {
        expect($audit->actor_kind)->toBe('System')->and($audit->performed_by)->toBeNull()
            ->and($audit->performed_at)->not->toBeNull()
            ->and($audit->after_values)->toContain('local-attestation-001')
            ->not->toContain('Synthetic-local-only-987!', $account->password, 'demo@example.test');
    }
    $before = $audits->toJson();
    $this->artisan('local:bootstrap-admin')->assertFailed();
    expect(DB::table('auth_accounts')->count())->toBe(1)->and(DB::table('audit_logs')->get()->toJson())->toBe($before);
});

it('refuses outside local even with the test database adapter', function (string $environment) {
    $this->app->instance('env', $environment);
    $this->artisan('local:bootstrap-admin')->assertFailed();
    expect(DB::table('operators')->count())->toBe(0);
})->with(['production', 'staging', 'testing']);

it('refuses noninteractive execution and the real command refuses the test database', function () {
    $this->artisan('local:bootstrap-admin', ['--no-interaction' => true])->assertFailed();
    $this->app->make(Kernel::class)->registerCommand(new BootstrapLocalAdmin);
    $this->artisan('local:bootstrap-admin')->assertFailed();
    expect(DB::table('operators')->count())->toBe(0);
});

it('preserves an existing Operator without trying to claim or create its account', function () {
    DB::table('operators')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Existing', 'role_reference' => 'Admin']);
    $before = DB::table('operators')->get()->toJson();
    $this->artisan('local:bootstrap-admin')->assertFailed();
    expect(DB::table('operators')->get()->toJson())->toBe($before)->and(DB::table('auth_accounts')->count())->toBe(0);
});

it('rejects weak credentials without persisting identity or audit', function () {
    bootstrapQuestions($this, 'short')->assertFailed();
    expect(DB::table('operators')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects mismatched confirmation without any provisioning', function () {
    bootstrapQuestions($this, 'Synthetic-local-only-987!', 'Different-local-only-987!')->assertFailed();
    expect(DB::table('operators')->count())->toBe(0)->and(DB::table('auth_accounts')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('enforces character minimum and byte maximum for multibyte passwords', function (string $password, bool $accepted) {
    $command = bootstrapQuestions($this, $password);
    if ($accepted) {
        $command->assertSuccessful();
        expect(Hash::check($password, DB::table('auth_accounts')->sole()->password))->toBeTrue();
        expect(DB::table('operators')->count())->toBe(1)->and(DB::table('audit_logs')->count())->toBe(2);
    } else {
        $command->assertFailed();
        expect(DB::table('operators')->count())->toBe(0)->and(DB::table('auth_accounts')->count())->toBe(0)
            ->and(DB::table('audit_logs')->count())->toBe(0);
    }
})->with([
    'eleven characters despite thirty-three bytes' => [str_repeat('界', 11), false],
    'twelve characters' => [str_repeat('界', 12), true],
    'exactly seventy-two bytes' => [str_repeat('界', 24), true],
    'seventy-three bytes' => [str_repeat('界', 24).'a', false],
]);

it('refuses hidden input failure without visible fallback or provisioning', function () {
    $command = new class extends IsolatedLocalAdminBootstrap
    {
        public bool $hiddenOnly = false;

        public function secret($question, $fallback = true)
        {
            $this->hiddenOnly = $fallback === false;
            throw new RuntimeException('Synthetic hidden-input failure');
        }
    };
    $this->app->make(Kernel::class)->registerCommand($command);
    $this->artisan('local:bootstrap-admin')
        ->expectsConfirmation('Authorize first-Admin bootstrap in local tourism_platform_dev?', 'yes')
        ->expectsQuestion('Operator display name', 'Local demonstration')
        ->expectsQuestion('Verified Operator email', 'demo@example.test')
        ->expectsQuestion('Non-secret email-control verification reference', 'local-attestation-001')
        ->expectsConfirmation('Have you independently verified control of this email and authorized this Operator as Admin?', 'yes')
        ->assertFailed();
    expect($command->hiddenOnly)->toBeTrue()->and(DB::table('operators')->count())->toBe(0)
        ->and(DB::table('auth_accounts')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rolls back both identities if audit insertion fails', function () {
    DB::statement("ALTER TABLE pg_temp.audit_logs ADD CONSTRAINT test_refuse_audit CHECK (action = 'impossible')");
    bootstrapQuestions($this)->assertFailed();
    expect(DB::table('operators')->count())->toBe(0)->and(DB::table('auth_accounts')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('refuses invalid target configuration before opening a connection', function (array $configuration) {
    $command = new class extends BootstrapLocalAdmin
    {
        public function verifyTarget(Connection $db): void
        {
            $this->assertTarget($db);
        }
    };
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn($configuration['driver']);
    $connection->shouldReceive('getConfig')->with('database')->andReturn($configuration['database']);
    $connection->shouldReceive('getConfig')->with('host')->andReturn($configuration['host']);
    $connection->shouldNotReceive('selectOne');
    expect(fn () => $command->verifyTarget($connection))->toThrow(RuntimeException::class);
})->with([
    [['driver' => 'pgsql', 'database' => 'tourism_platform_test', 'host' => 'postgres']],
    [['driver' => 'pgsql', 'database' => 'tourism_platform_dev', 'host' => 'remote.example']],
    [['driver' => 'sqlite', 'database' => 'tourism_platform_dev', 'host' => 'postgres']],
]);

it('requires explicit verification attestation before accepting a password', function () {
    $this->artisan('local:bootstrap-admin')
        ->expectsConfirmation('Authorize first-Admin bootstrap in local tourism_platform_dev?', 'yes')
        ->expectsQuestion('Operator display name', 'Local demonstration')
        ->expectsQuestion('Verified Operator email', 'demo@example.test')
        ->expectsQuestion('Non-secret email-control verification reference', 'local-attestation-001')
        ->expectsConfirmation('Have you independently verified control of this email and authorized this Operator as Admin?', 'no')
        ->assertFailed();
    expect(DB::table('auth_accounts')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
});

it('serializes bootstrap ownership across independent PostgreSQL connections', function () {
    config(['database.connections.bootstrap_lock_test' => config('database.connections.pgsql')]);
    $other = DB::connection('bootstrap_lock_test');
    $first = DB::connection();
    try {
        expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($other->selectOne('SELECT pg_backend_pid() AS pid')->pid);
        $first->beginTransaction();
        $first->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['local-admin-bootstrap-v1']);
        $other->beginTransaction();
        expect($other->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', ['local-admin-bootstrap-v1'])->acquired)->toBeFalse();
        $first->rollBack();
        expect($other->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', ['local-admin-bootstrap-v1'])->acquired)->toBeTrue();
    } finally {
        if ($first->transactionLevel()) {
            $first->rollBack();
        }
        if ($other->transactionLevel()) {
            $other->rollBack();
        }
        DB::purge('bootstrap_lock_test');
    }
});
