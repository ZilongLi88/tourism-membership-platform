<?php

namespace App\Support\Application\Admin;

use App\Services\GuestMatchingService;
use App\Support\Customers\RegistrationData;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Illuminate\Support\Facades\Crypt;
use Ramsey\Uuid\Uuid;

final readonly class EnrollmentReview
{
    public function __construct(private GuestMatchingService $matching, private ServiceEvidence $evidence, private ServiceAccess $access, private ReviewGate $gate) {}

    /** @return array{handoff:string, expires_at:string} */
    public function issue(OperationContext $operation, string $customer, RegistrationData $data, string $method, string $reference, string $reason): array
    {
        $this->gate->available();
        $review = json_encode(['method' => $method, 'evidence_reference' => $reference, 'reason' => $reason], JSON_THROW_ON_ERROR);
        // Stable server-derived intent; neither browser UUID nor fresh retry identity.
        $intent = Uuid::uuid5(Uuid::NAMESPACE_URL, 'a6-enrollment:'.$operation->operationKey)->toString();
        $identity = $this->matching->approveRegistration($operation, $customer, $intent, $data, $review);
        $input = $this->evidence->input($operation, new JsonObject((object) ['approval_id' => $identity->guestApprovalId]));
        $ids = new OperationIds;
        // Approval is service-owned and durable. Never release a handoff before its
        // issuance audit commits; an interrupted second step resumes the same approval.
        (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customer, $identity, $input, $ids, $reason): void {
            $this->access->admin($scope->connection, $scope->operation->actor);
            $row = $scope->connection->table('customers')->where('id', $customer)->lockForUpdate()->first();
            if ($identity->expiresAt->isPast() || $row === null || $row->registered_at !== null || $scope->connection->table('auth_accounts')->where('customer_id', $customer)->exists()) {
                throw new ApplicationError('invalid_guest_approval');
            }
            if ($this->evidence->replay($scope, SourceType::Customer, $customer, 'guest-handoff.issued', $input) === null) {
                $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $customer), 'guest-handoff.issued', $reason, $input,
                    new JsonObject((object) ['approval_id' => $identity->guestApprovalId, 'purpose' => 'guest-enrollment-v1', 'expires_at' => $identity->expiresAt->toIso8601String()]));
            }
        });

        return ['handoff' => Crypt::encryptString(json_encode(['purpose' => 'guest-enrollment-v1', 'approval' => $identity->guestApprovalId], JSON_THROW_ON_ERROR)), 'expires_at' => $identity->expiresAt->toIso8601String()];
    }
}
