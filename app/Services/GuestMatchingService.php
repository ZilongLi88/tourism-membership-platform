<?php

namespace App\Services;

use App\Support\Authentication\PhoneNumber;
use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use InvalidArgumentException;
use stdClass;

final readonly class GuestMatchingService
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private ServiceAccess $access, private Encrypter $encrypter) {}

    /** Exact CRM search aids only. A single candidate is NOT identity proof. */
    public function reviewCandidates(ActorContext $actor, ?string $customerId = null, ?string $name = null, ?string $phone = null): stdClass
    {
        $this->access->admin($this->evidence->db, $actor);
        if ($customerId === null && $name === null && $phone === null) {
            throw new InvalidArgumentException('Supply an explicit lookup input.');
        }
        $query = $this->evidence->db->table('customers');
        foreach (['id' => $customerId, 'display_name' => $name, 'phone' => $phone] as $column => $value) {
            if ($value !== null) {
                if (trim($value) === '') {
                    throw new InvalidArgumentException('Search inputs cannot be blank.');
                }
                $query->where($column, $value);
            }
        }
        $count = $query->count();

        return (object) ['outcome' => $count === 0 ? 'NoMatch' : ($count === 1 ? 'Candidate' : 'Ambiguous'), 'total' => $count,
            'candidates' => $query->orderBy('id')->limit(100)->get(['id', 'display_name', 'phone', 'registered_at'])->all()];
    }

    public function approveLink(OperationContext $operation, string $customerId, string $email, string $verificationEvidence): string
    {
        $email = $this->email($email);
        if (trim($verificationEvidence) === '') {
            throw new InvalidArgumentException('Admin verification evidence is required, not contact equality alone.');
        }
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['customer_id' => $customerId, 'email' => $email, 'verification_evidence' => $verificationEvidence]));
        $result = (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customerId, $email, $verificationEvidence, $ids, $input) {
            $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->customers($scope, [$customerId]);
            $this->assertUnclaimed($scope, $customerId, $email);
            $replay = $this->evidence->replay($scope, SourceType::Customer, $customerId, 'guest-link.approved', $input);
            if ($replay !== null) {
                return $replay;
            }
            $now = $scope->operation->clock->now()->utc();
            $result = new JsonObject((object) ['approval_id' => $ids->for('guest-link.approved:receipt'), 'customer_id' => $customerId,
                'email' => $email, 'expires_at' => $now->addMinutes(30)->format('Y-m-d H:i:s.uP')]);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $customerId), 'guest-link.approved',
                $verificationEvidence, $input, $result);

            return $result->object();
        });

        // Authenticated encryption binds the proof; neither proof nor credentials are written to audit.
        // Replays retain the original expiry, even though encryption uses a fresh nonce.
        return $this->encrypter->encrypt(json_encode($result, JSON_THROW_ON_ERROR), false);
    }

    public function validateApprovalInTransaction(TransactionScope $scope, string $proof, string $customerId, string $email): stdClass
    {
        $this->evidence->assertScope($scope);
        $email = $this->email($email);
        try {
            $data = json_decode($this->encrypter->decrypt($proof, false), false, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $error) {
            throw new ApplicationError('invalid_guest_approval');
        }
        if (! $data instanceof stdClass || ! isset($data->approval_id, $data->customer_id, $data->email, $data->expires_at)
            || $data->customer_id !== $customerId || $data->email !== $email) {
            throw new ApplicationError('invalid_guest_approval');
        }
        $approval = $scope->connection->table('audit_logs')->where('id', $data->approval_id)->where('action', 'guest-link.approved')
            ->where('entity_type', SourceType::Customer->value)->where('entity_id', $customerId)->where('actor_kind', 'Operator')->first();
        if ($approval === null) {
            throw new ApplicationError('invalid_guest_approval');
        }
        $recorded = json_decode($approval->after_values, false, 512, JSON_THROW_ON_ERROR)->result;
        (new JsonObject($recorded))->assertSame(new JsonObject($data));
        if (CarbonImmutable::parse($data->expires_at) <= $scope->operation->clock->now()) {
            throw new ApplicationError('guest_approval_expired');
        }
        $this->assertUnclaimed($scope, $customerId, $email);

        // Caller must hold the Customer lock and independently verify email control before S5 provisioning.
        return $data;
    }

    /** Versioned phone enrollment approval; old email approvals remain a separate contract. */
    public function approveRegistration(OperationContext $operation, string $customerId, string $intentId, RegistrationData $data, string $verificationEvidence): RegistrationIdentity
    {
        if (trim($verificationEvidence) === '') {
            throw new InvalidArgumentException('Completed same-person review evidence is required.');
        }
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['customer_id' => $customerId, 'intent_id' => $intentId,
            'profile' => $data->json()->object(), 'verification_evidence' => $verificationEvidence]));
        $result = (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customerId, $intentId, $data, $verificationEvidence, $ids, $input) {
            $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->customers($scope, [$customerId]);
            $replay = $this->evidence->replay($scope, SourceType::Customer, $customerId, 'guest-registration.approved.v2', $input);
            if ($replay !== null) {
                return $replay;
            }
            $customer = $scope->connection->table('customers')->where('id', $customerId)->first();
            if ($customer->registered_at !== null || $scope->connection->table('auth_accounts')->where('customer_id', $customerId)->exists()
                || ($customer->date_of_birth !== null && $customer->date_of_birth !== $data->dateOfBirth)
                || ($customer->phone !== null && PhoneNumber::parse($customer->phone)->e164 !== $data->phone)) {
                throw new ApplicationError('guest_link_requires_review');
            }
            $identity = new RegistrationIdentity($intentId, $data, $verificationEvidence,
                $scope->operation->clock->now()->addMinutes(30), $customerId, $ids->for('guest-registration.approved.v2:receipt'),
                $scope->connection->table('referral_relationships')->where('referred_customer_id', $customerId)->value('id'));
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $customerId), 'guest-registration.approved.v2',
                $verificationEvidence, $input, $identity->json());

            return $identity->json()->object();
        });

        return new RegistrationIdentity($result->intent_id, $data, $result->evidence_reference,
            CarbonImmutable::parse($result->expires_at), $result->customer_id, $result->approval_id, $result->referral_id);
    }

    public function validateRegistrationInTransaction(TransactionScope $scope, RegistrationIdentity $identity): void
    {
        $this->evidence->assertScope($scope);
        $row = $scope->connection->table('audit_logs')->where('id', $identity->guestApprovalId)
            ->where('entity_type', 'Customer')->where('entity_id', $identity->customerId)
            ->where('action', 'guest-registration.approved.v2')->where('actor_kind', 'Operator')->first();
        if ($row === null) {
            throw new ApplicationError('invalid_guest_approval');
        }
        $identity->json()->assertSame(new JsonObject(json_decode($row->after_values, false, 512, JSON_THROW_ON_ERROR)->result));
    }

    private function email(string $email): string
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid account email is required.');
        }

        return $email;
    }

    private function assertUnclaimed(TransactionScope $scope, string $customerId, string $email): void
    {
        $customer = $scope->connection->table('customers')->where('id', $customerId)->first();
        if ($customer === null || $customer->registered_at !== null || $scope->connection->table('auth_accounts')
            ->where(fn ($query) => $query->where('customer_id', $customerId)->orWhere('email', $email))->exists()) {
            throw new ApplicationError('guest_link_requires_review');
        }
    }
}
