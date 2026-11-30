<?php

namespace App\Support\Authentication;

use App\Support\Services\ApplicationError;
use App\Support\Services\OperationContext;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use stdClass;

/** Technical proof primitives only. No SMS, registration, password mutation or authorization decisions. */
final readonly class ProofConsumption
{
    public function __construct(private Connection $connection, private ProofSecrets $secrets, private string $keyId) {}

    /** Owns a short verification transaction so a wrong code commits its failed attempt. */
    public function verifyOtp(OperationContext $operation, string $id, string $purpose, string $context, string $sessionDigest, #[\SensitiveParameter] string $code): bool
    {
        return (new Transactions($this->connection))->run($operation, function (TransactionScope $scope) use ($id, $purpose, $context, $sessionDigest, $code): bool {
            $row = $this->lock($scope, 'phone_otp_challenges', $id);
            if ($row === null || $row->purpose !== $purpose || $row->key_id !== $this->keyId
                || ! hash_equals($row->context_digest, $context) || ! hash_equals($row->session_binding_digest, $sessionDigest)
                || ! $this->supportedDestination($row->phone_e164) || $row->sent_at === null || $row->verified_at !== null || $row->attempt_count >= $row->attempt_limit || ! $this->usable($row)) {
                return false;
            }
            $valid = $this->secrets->matches($code, $row->code_mac, $id, $purpose, $row->phone_e164, $context);
            $changes = ['attempt_count' => $row->attempt_count + 1];
            if ($valid) {
                $changes['verified_at'] = $scope->connection->raw('clock_timestamp()');
            }
            $scope->connection->table('phone_otp_challenges')->where('id', $id)->update($changes);

            return $valid;
        });
    }

    public function consumeOtpInTransaction(TransactionScope $scope, string $id, string $purpose, string $context, string $sessionDigest): void
    {
        $row = $this->lock($scope, 'phone_otp_challenges', $id);
        if ($row === null || ! $this->usable($row) || ! $this->supportedDestination($row->phone_e164) || $row->verified_at === null || $row->purpose !== $purpose
            || ! hash_equals($row->context_digest, $context) || ! hash_equals($row->session_binding_digest, $sessionDigest)) {
            throw new ApplicationError('invalid_authentication_proof');
        }
        $scope->connection->table('phone_otp_challenges')->where('id', $id)->update(['consumed_at' => $scope->connection->raw('clock_timestamp()')]);
    }

    /** Caller supplies server-computed credential-state binding; this never changes the password. */
    public function consumeResetInTransaction(TransactionScope $scope, string $id, #[\SensitiveParameter] string $token, string $credentialDigest, string $sessionDigest): void
    {
        $row = $this->lock($scope, 'customer_password_reset_grants', $id);
        if ($row === null || ! $this->usable($row) || ! hash_equals($row->token_digest, hash('sha256', $token))
            || ! hash_equals($row->credential_state_digest, $credentialDigest) || ! hash_equals($row->session_binding_digest, $sessionDigest)) {
            throw new ApplicationError('invalid_authentication_proof');
        }
        $scope->connection->table('customer_password_reset_grants')->where('id', $id)->update(['consumed_at' => $scope->connection->raw('clock_timestamp()')]);
    }

    private function supportedDestination(string $phone): bool
    {
        try {
            return PhoneNumber::parse($phone)->supportsPhaseOneOtp;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private function usable(stdClass $row): bool
    {
        return $row->consumed_at === null && $row->invalidated_at === null && $row->unexpired;
    }

    /** Closed internal table names only; acquire identity before proof locks, re-read after waiting. */
    private function lock(TransactionScope $scope, string $table, string $id): ?stdClass
    {
        $scope->assertActive();
        if ($scope->connection !== $this->connection) {
            throw new \LogicException('Authentication proof must use its owning transaction connection.');
        }
        $db = $scope->connection;
        if (! Str::isUuid($id)) {
            return null;
        }
        $initial = $db->table($table)->where('id', $id)->first();
        if ($initial === null) {
            return null;
        }
        if ($initial->customer_id !== null) {
            $db->table('customers')->where('id', $initial->customer_id)->lockForUpdate()->first();
        }
        if ($initial->auth_account_id !== null) {
            $account = $db->table('auth_accounts')->where('id', $initial->auth_account_id)->lockForUpdate()->first();
            if ($account === null || $account->disabled_at !== null || $account->customer_id !== $initial->customer_id) {
                return null;
            }
        }

        return $db->table($table)->selectRaw('*, expires_at > clock_timestamp() AS unexpired')->where('id', $id)->lockForUpdate()->first();
    }
}
