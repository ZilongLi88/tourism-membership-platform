<?php

namespace App\Services;

use App\Models\ManualVipGrant;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use stdClass;

final readonly class ManualVipGrantService
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private ServiceAccess $access,
        private MembershipService $membership, private NotificationService $notifications) {}

    public function grant(OperationContext $operation, string $customerId, BusinessDate $start, string $reason, string $historicalEvidence): ManualVipGrant
    {
        if (trim($reason) === '' || trim($historicalEvidence) === '') {
            throw new InvalidArgumentException('Explicit grant reason and historical Customer evidence are required.');
        }
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['customer_id' => $customerId, 'start' => $start->value,
            'reason' => $reason, 'historical_evidence' => $historicalEvidence]));

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customerId, $start, $reason, $historicalEvidence, $ids, $input) {
            $operator = $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->customers($scope, [$customerId]);
            $replay = $this->evidence->replay($scope, SourceType::Customer, $customerId, 'manual-vip.granted', $input);
            if ($replay !== null) {
                return ManualVipGrant::on($scope->connection->getName())->findOrFail($replay->id);
            }
            $at = $scope->operation->clock->now()->utc();
            if ($start->value < BusinessDate::fromInstant($at)->value
                || $scope->connection->table('manual_vip_grants')->where('customer_id', $customerId)->exists()) {
                throw new ApplicationError('policy_pending');
            }
            $id = $ids->for('grant');
            $scope->connection->table('manual_vip_grants')->insert([
                'id' => $id, 'customer_id' => $customerId, 'granted_by' => $operator, 'granted_at' => $at->format('Y-m-d H:i:s.uP'),
                'effective_from' => $start->midnightUtc()->format('Y-m-d H:i:s.uP'),
                'expires_at' => $start->shiftMonths(12)->midnightUtc()->format('Y-m-d H:i:s.uP'),
                'reason' => $reason, 'note' => $historicalEvidence,
                'source_key' => 'manual-grant:'.hash('sha256', $customerId.':'.$scope->operation->operationKey),
            ]);
            $this->membership->recordChangeInTransaction($scope, $customerId, 'Manual VIP grant: '.$reason, $ids);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $customerId), 'manual-vip.granted', $reason, $input,
                new JsonObject((object) ['id' => $id]));
            $this->notifications->recordInTransaction($scope, new NotificationMessage(new SourceReference(SourceType::ManualVipGrant, $id),
                'granted', $customerId, 'manual_vip_granted', new JsonObject((object) ['channel' => 'in_app', 'start_date' => $start->value,
                    'expiry_date' => $start->shiftMonths(12)->value])));

            return ManualVipGrant::on($scope->connection->getName())->findOrFail($id);
        });
    }

    public function evaluateExpiry(OperationContext $operation, string $grantId): stdClass
    {
        $ids = new OperationIds;
        $row = $this->evidence->db->table('manual_vip_grants')->where('id', $grantId)->first();
        if ($row === null) {
            throw new ApplicationError('grant_not_found');
        }
        $input = $this->evidence->input($operation, new JsonObject((object) ['grant_id' => $grantId]));

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($row, $grantId, $ids, $input) {
            $this->access->customer($scope->connection, $scope->operation->actor, $row->customer_id);
            $this->locks->customers($scope, [$row->customer_id]);
            $replay = $this->evidence->replay($scope, SourceType::Customer, $row->customer_id, 'manual-vip.expiry-evaluated', $input);
            if ($replay !== null) {
                return $replay;
            }
            $grant = $scope->connection->table('manual_vip_grants')->where('id', $grantId)->first();
            if (CarbonImmutable::parse($grant->expires_at) > $scope->operation->clock->now()) {
                throw new ApplicationError('grant_not_expired');
            }
            $result = $this->membership->recordChangeInTransaction($scope, $row->customer_id, 'Manual VIP expiry '.$grantId, $ids);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $row->customer_id), 'manual-vip.expiry-evaluated',
                'Evaluate exclusive manual VIP expiry', $input, new JsonObject($result));

            return $result;
        });
    }
}
