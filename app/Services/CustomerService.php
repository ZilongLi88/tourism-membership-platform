<?php

namespace App\Services;

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Authentication\ProofConsumption;
use App\Support\Bookings\GuestIdentityConflict;
use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use App\Support\Customers\RegistrationPhoneProof;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use stdClass;

/** Registration and ordinary profile mutation only; no login, recovery or benefit grants. */
final readonly class CustomerService
{
    public function __construct(
        private ServiceEvidence $evidence,
        private PostgresLocks $locks,
        private ProofConsumption $proofs,
        private GuestMatchingService $matching,
        private MembershipService $membership,
        private ReferralService $referrals,
        private AuditWriter $audit,
        private NotificationService $notifications,
        private GuestIdentityConflict $guestConflicts,
    ) {}

    public function registerNew(OperationContext $operation, RegistrationIdentity $identity, RegistrationPhoneProof $proof, #[\SensitiveParameter] string $password): stdClass
    {
        if ($identity->customerId !== null) {
            throw new ApplicationError('registration_requires_review');
        }

        return $this->register($operation, $identity, $proof, $password, false);
    }

    public function registerVerifiedGuest(OperationContext $operation, RegistrationIdentity $identity, RegistrationPhoneProof $proof, #[\SensitiveParameter] string $password): stdClass
    {
        if ($identity->customerId === null) {
            throw new ApplicationError('registration_requires_review');
        }

        return $this->register($operation, $identity, $proof, $password, true);
    }

    private function register(OperationContext $operation, RegistrationIdentity $identity, RegistrationPhoneProof $proof, #[\SensitiveParameter] string $password, bool $guest): stdClass
    {
        $this->command($operation);
        // Preauthenticated enrollment is a server-held session/identity result, not a Customer/Admin override.
        if ($operation->actor->kind !== AuditActorKind::System || $operation->actor->initiatingAccountId !== null || $operation->actor->initiatingCustomerId !== null) {
            throw new ApplicationError('registration_requires_review');
        }
        $this->password($password);
        if ($identity->data->dateOfBirth > BusinessDate::fromInstant($operation->clock->now())->value) {
            throw new InvalidArgumentException('Date of birth cannot be in the future.');
        }
        $ids = new OperationIds;
        $action = $guest ? 'customer.guest-registered' : 'customer.registered';
        $input = $this->evidence->input($operation, new JsonObject((object) ['identity' => $identity->json()->object(), 'challenge_id' => $proof->challengeId]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($identity, $proof, $password, $guest, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->locks->enrollment($scope, $scope->operation->operationKey, $identity->intentId);
            $this->guestConflicts->lock($scope, [$identity->data->name]);
            if ($guest) {
                $this->locks->customers($scope, [$identity->customerId]);
            }
            $replay = $this->evidence->replay($scope, SourceType::Customer, $identity->customerId, $action, $input);
            if ($replay !== null) {
                if (! $guest) {
                    $this->locks->customers($scope, [$replay->customer_id]);
                }
                $account = $db->table('auth_accounts')->where('id', $replay->auth_account_id)->where('customer_id', $replay->customer_id)->lockForUpdate()->first();
                if ($account === null || $account->disabled_at !== null || ! Hash::check($password, $account->password)) {
                    throw new ApplicationError('registration_requires_review');
                }
                // A receipt is not an authentication session. The original session binding is still required.
                $challenge = $db->table('phone_otp_challenges')->where('id', $proof->challengeId)->first();
                if ($challenge === null || ! hash_equals($challenge->session_binding_digest, $proof->sessionDigest)) {
                    throw new ApplicationError('invalid_authentication_proof');
                }

                return $replay;
            }
            // A consumed enrollment intent cannot create another Customer through a newly issued challenge/key.
            if ($db->table('audit_logs')->whereIn('action', ['customer.registered', 'customer.guest-registered'])
                ->whereRaw("after_values #>> '{request,arguments,identity,intent_id}' = ?", [$identity->intentId])->exists()) {
                throw new ApplicationError('registration_requires_review');
            }
            if (! $db->selectOne('SELECT ?::timestamptz > clock_timestamp() AS valid', [$identity->expiresAt])->valid) {
                throw new ApplicationError('registration_requires_review');
            }
            if ($guest) {
                $this->matching->validateRegistrationInTransaction($scope, $identity);
                $customer = $db->table('customers')->where('id', $identity->customerId)->first();
                $account = $db->table('auth_accounts')->where('customer_id', $identity->customerId)->lockForUpdate()->first();
                if ($customer->registered_at !== null || $account !== null
                    || ($customer->date_of_birth !== null && $customer->date_of_birth !== $identity->data->dateOfBirth)
                    || ($customer->phone !== null && PhoneNumber::parse($customer->phone)->e164 !== $identity->data->phone)) {
                    throw new ApplicationError('registration_requires_review');
                }
                $this->referrals->validateContinuityInTransaction($scope, $identity->customerId, $identity->expectedReferralId);
            }
            // Check immutable target before ProofConsumption locks anything; never lock an unrelated Customer out of order.
            $challenge = $db->table('phone_otp_challenges')->where('id', $proof->challengeId)->first();
            if ($challenge === null || $challenge->customer_id !== $identity->customerId || $challenge->auth_account_id !== null
                || $challenge->intent_id !== $identity->intentId || $challenge->phone_e164 !== $identity->data->phone) {
                throw new ApplicationError('invalid_authentication_proof');
            }
            $this->proofs->consumeOtpInTransaction($scope, $proof->challengeId, 'registration', $identity->contextDigest(), $proof->sessionDigest);
            $id = $identity->customerId ?? $ids->for('customer');
            $values = get_object_vars($identity->data->json()->object()) + [
                'registered_at' => $scope->operation->clock->now()->utc(), 'registration_source' => 'verified-registration-v2', 'member_status' => 'Active',
            ];
            if ($guest) {
                $this->change($scope, $ids, $id, $values, 'registration');
                // A phone change trigger clears verification, even on the same UPDATE. Record fresh proof separately.
                $this->change($scope, $ids, $id, ['phone_verified_at' => $challenge->verified_at], 'verification');
            } else {
                $db->table('customers')->insert(['id' => $id, 'phone_verified_at' => $challenge->verified_at] + $values);
            }
            $account = new AuthAccount;
            $account->setConnection($db->getName());
            $account->forceFill(['id' => $ids->for('auth-account'), 'customer_id' => $id, 'password' => $password]);
            $account->save();
            $this->membership->recordChangeInTransaction($scope, $id, 'Completed member registration; preserve factual history', $ids, 'registration');
            $result = new JsonObject((object) ['customer_id' => $id, 'auth_account_id' => $account->getKey(), 'status' => 'Active']);
            $this->finish($scope, $ids, $id, $action, $input, $result);

            return $result->object();
        });
    }

    /** @param array<string, mixed> $changes */
    public function updateProfile(OperationContext $operation, string $customerId, array $changes, #[\SensitiveParameter] ?string $currentPassword = null): stdClass
    {
        $this->command($operation);
        $changes = $this->profile($changes, $operation);
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['changes' => (object) $changes]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($customerId, $changes, $currentPassword, $ids, $input): stdClass {
            $this->guestConflicts->lock($scope, isset($changes['display_name']) ? [$changes['display_name']] : []);
            $this->locks->customers($scope, [$customerId]);
            $actor = $scope->operation->actor;
            $account = $scope->connection->table('auth_accounts')->where('customer_id', $customerId)->lockForUpdate()->first();
            $customer = $scope->connection->table('customers')->where('id', $customerId)->first();
            // No inferred Admin power or open System-context profile route.
            if ($actor->kind !== AuditActorKind::System || $actor->initiatingCustomerId !== $customerId
                || $account === null || $actor->initiatingAccountId !== $account->id || $account->disabled_at !== null || $customer->registered_at === null) {
                throw new ApplicationError('forbidden');
            }
            $replay = $this->evidence->replay($scope, SourceType::Customer, $customerId, 'customer.profile-updated', $input);
            $sensitive = false;
            foreach (['display_name', 'date_of_birth', 'phone'] as $field) {
                $sensitive = $sensitive || (array_key_exists($field, $changes) && $changes[$field] !== $customer->{$field});
            }
            if (($replay->identity_change ?? $sensitive) && ($currentPassword === null || ! Hash::check($currentPassword, $account->password))) {
                throw new ApplicationError('authentication_required');
            }
            if ($replay !== null) {
                return $replay;
            }
            $this->change($scope, $ids, $customerId, $changes, 'profile');
            $result = new JsonObject((object) ['customer_id' => $customerId, 'identity_change' => $sensitive]);
            $this->finish($scope, $ids, $customerId, 'customer.profile-updated', $input, $result);

            return $result->object();
        });
    }

    private function command(OperationContext $operation): void
    {
        // Arguments are explicit; arbitrary command payloads could accidentally persist credentials/proofs.
        if (get_object_vars($operation->command->object()) !== []) {
            throw new InvalidArgumentException('Customer operations require an empty auxiliary command.');
        }
    }

    private function password(#[\SensitiveParameter] string $password): void
    {
        if (trim($password) === '' || Hash::isHashed($password)) {
            throw new InvalidArgumentException('A new password is required.');
        }
        // Match the existing application password policy, without introducing a new registration policy.
        $rules = ['required', 'string', Password::defaults()];
        if (Validator::make(['password' => $password], ['password' => $rules])->fails()) {
            throw new InvalidArgumentException('Password does not meet the configured requirements.');
        }
    }

    /** @param array<string, mixed> $changes
     * @return array<string, string|null> */
    private function profile(array $changes, OperationContext $operation): array
    {
        if ($changes === [] || array_diff(array_keys($changes), ['name', 'phone', 'date_of_birth', 'email', 'home_address']) !== []) {
            throw new InvalidArgumentException('Unsupported profile fields.');
        }
        $result = [];
        foreach ($changes as $field => $value) {
            if (! is_string($value) && ! ($value === null && in_array($field, ['email', 'home_address'], true))) {
                throw new InvalidArgumentException('Invalid profile field value.');
            }
            $result[$field === 'name' ? 'display_name' : $field] = match ($field) {
                'name' => IdentityName::normalize($value),
                'phone' => PhoneNumber::parse($value)->e164,
                'date_of_birth' => BusinessDate::parse($value)->value,
                'email' => RegistrationData::email($value),
                'home_address' => RegistrationData::address($value),
                default => throw new InvalidArgumentException('Unsupported profile field.'),
            };
        }
        if (isset($result['date_of_birth']) && $result['date_of_birth'] > BusinessDate::fromInstant($operation->clock->now())->value) {
            throw new InvalidArgumentException('Date of birth cannot be in the future.');
        }

        return $result;
    }

    /** @param array<string, mixed> $values */
    private function change(TransactionScope $scope, OperationIds $ids, string $id, array $values, string $occurrence): void
    {
        $profileBefore = $occurrence === 'profile' ? $this->profileSnapshot($scope, $id) : null;
        $before = $this->identity($scope, $id);
        $scope->connection->table('customers')->where('id', $id)->update($values + ['updated_at' => $scope->connection->raw('clock_timestamp()')]);
        $after = $this->identity($scope, $id);
        if ($before->json !== $after->json) {
            $this->audit->recordInTransaction($scope, $ids->for('identity:'.$occurrence), new SourceReference(SourceType::Customer, $id),
                'customer_identity_changed', 'Explicit verified registration or authenticated profile change', $before, $after);
        }
        if ($profileBefore !== null) {
            $this->audit->recordInTransaction($scope, $ids->for('profile:evidence'), new SourceReference(SourceType::Customer, $id),
                'customer_profile_changed', 'Authenticated profile edit', $profileBefore, $this->profileSnapshot($scope, $id));
        }
    }

    private function profileSnapshot(TransactionScope $scope, string $id): JsonObject
    {
        $data = json_decode($scope->connection->table('customers')->where('id', $id)->selectRaw('to_jsonb(customers) AS data')->first()->data, true, 512, JSON_THROW_ON_ERROR);

        return new JsonObject((object) array_intersect_key($data, array_flip(['display_name', 'date_of_birth', 'phone', 'phone_verified_at', 'email', 'home_address'])));
    }

    private function identity(TransactionScope $scope, string $id): JsonObject
    {
        $data = json_decode($scope->connection->table('customers')->where('id', $id)->selectRaw('to_jsonb(customers) AS data')->first()->data, true, 512, JSON_THROW_ON_ERROR);

        return new JsonObject((object) array_intersect_key($data, array_flip(['display_name', 'date_of_birth', 'phone', 'phone_verified_at'])));
    }

    private function finish(TransactionScope $scope, OperationIds $ids, string $id, string $action, JsonObject $input, JsonObject $result): void
    {
        $target = new SourceReference(SourceType::Customer, $id);
        $this->evidence->record($scope, $ids, $target, $action, 'Completed explicit customer operation', $input, $result);
        $this->notifications->recordInTransaction($scope, new NotificationMessage($target,
            $action.':'.hash('sha256', $scope->operation->operationKey), $id, $action, new JsonObject((object) ['channel' => 'in_app', 'customer_id' => $id])));
    }
}
