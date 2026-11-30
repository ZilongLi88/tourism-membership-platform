<?php

namespace App\Console\Commands;

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Models\Operator;
use App\Support\Services\ActorContext;
use App\Support\Services\AuditWriter;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\TransactionScope;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BootstrapLocalAdmin extends Command
{
    protected $signature = 'local:bootstrap-admin';

    protected $description = 'Interactively bootstrap the first Admin in the approved local demonstration database only';

    public function handle(AuditWriter $audit, Clock $clock): int
    {
        try {
            if (! $this->input->isInteractive() || ! app()->environment('local')) {
                throw new RuntimeException('Interactive local execution required.');
            }
            $db = DB::connection();
            $this->assertTarget($db);
            $this->assertEmpty($db);
            if (! $this->confirm('Authorize first-Admin bootstrap in local tourism_platform_dev?', false)) {
                return self::FAILURE;
            }
            $name = $this->ask('Operator display name');
            $email = Str::lower(trim((string) $this->ask('Verified Operator email')));
            $reference = $this->ask('Non-secret email-control verification reference');
            if (Validator::make(['name' => $name, 'email' => $email, 'reference' => $reference], [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email:rfc', 'max:255'],
                'reference' => ['required', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._\/-]{2,99}\z/'],
            ])->fails() || ! $this->confirm('Have you independently verified control of this email and authorized this Operator as Admin?', false)) {
                $this->error('Valid identity and explicit verification evidence are required.');

                return self::FAILURE;
            }
            // Never fall back to visible input or accept credentials in argv/environment.
            $password = $this->secret('New password (at least 12 characters, at most 72 bytes)', false);
            $confirmation = $this->secret('Confirm password', false);
            if (! is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72 || $password !== $confirmation) {
                $this->error('Password must contain at least 12 characters, use at most 72 bytes, and match confirmation.');

                return self::FAILURE;
            }
            $hash = Hash::make($password);
            unset($password, $confirmation);
            $operation = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::System),
                'local-admin-bootstrap-v1', new JsonObject((object) ['verification_reference' => $reference]), $clock);
            $db->transaction(function () use ($db, $audit, $clock, $name, $email, $reference, $hash, $operation): void {
                // Serialize this controlled bootstrap without granting runtime table-level UPDATE.
                $db->statement('SET LOCAL lock_timeout = \'5s\'');
                $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['local-admin-bootstrap-v1']);
                $this->assertEmpty($db);
                $now = $clock->now();
                $operator = new Operator;
                $operator->setConnection($db->getName());
                $operator->forceFill(['display_name' => $name, 'role_reference' => 'Admin'])->save();
                $account = new AuthAccount;
                $account->setConnection($db->getName());
                $account->forceFill(['operator_id' => $operator->getKey(), 'customer_id' => null,
                    'email' => $email, 'password' => $hash, 'email_verified_at' => $now,
                    'disabled_at' => null, 'remember_token' => null])->save();
                $scope = new TransactionScope($db, $operation);
                try {
                    $audit->recordInTransaction($scope, (string) Str::uuid(),
                        new SourceReference(SourceType::Operator, (string) $operator->getKey()),
                        'local-admin.operator-created', 'Explicit local bootstrap authorization', after: new JsonObject((object) [
                            'role_reference' => 'Admin', 'verification_reference' => $reference,
                        ]));
                    $audit->recordInTransaction($scope, (string) Str::uuid(),
                        new SourceReference(SourceType::AuthAccount, (string) $account->getKey()),
                        'local-admin.account-created', 'Controlled local credential provisioning', after: new JsonObject((object) [
                            'operator_id' => (string) $operator->getKey(), 'enabled' => true,
                            'email_control_verified' => true, 'verification_reference' => $reference,
                        ]));
                } finally {
                    $scope->close();
                }
            });
            $this->info('Local Admin created with audit evidence. Sign in at /admin/login.');

            return self::SUCCESS;
        } catch (Throwable) {
            // No raw SQL/bindings, credentials or identity values in output/logging.
            $this->error('Bootstrap refused or failed. No partial provisioning committed. Check the local target, existing accounts and provisioning prerequisites.');

            return self::FAILURE;
        }
    }

    protected function assertTarget(Connection $db): void
    {
        if (! app()->environment('local') || $db->getDriverName() !== 'pgsql'
            || $db->getConfig('database') !== 'tourism_platform_dev'
            || ! in_array($db->getConfig('host'), ['postgres', '127.0.0.1', 'localhost', '::1'], true)
            || $db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_dev') {
            throw new RuntimeException('Unapproved bootstrap target.');
        }
    }

    private function assertEmpty(Connection $db): void
    {
        if ($db->table('operators')->exists() || $db->table('auth_accounts')->exists()) {
            throw new RuntimeException('Bootstrap requires no existing Operators or AuthAccounts.');
        }
    }
}
