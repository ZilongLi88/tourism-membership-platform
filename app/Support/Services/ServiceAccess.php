<?php

namespace App\Support\Services;

use App\Enums\AuditActorKind;
use Illuminate\Database\Connection;

/** Guards for server-established context; this is not HTTP authentication or a Policy. */
final class ServiceAccess
{
    public function admin(Connection $db, ActorContext $actor): string
    {
        if ($actor->kind !== AuditActorKind::Operator || $actor->operatorId === null
            || ! $db->table('operators')->where('id', $actor->operatorId)->where('role_reference', 'Admin')->exists()) {
            throw new ApplicationError('forbidden');
        }
        if ($actor->initiatingAccountId !== null && ! $db->table('auth_accounts')->where('id', $actor->initiatingAccountId)
            ->where('operator_id', $actor->operatorId)->whereNull('disabled_at')->whereNotNull('email_verified_at')->exists()) {
            throw new ApplicationError('forbidden');
        }

        return $actor->operatorId;
    }

    public function customer(Connection $db, ActorContext $actor, string $customerId): void
    {
        if ($actor->kind === AuditActorKind::Operator) {
            $this->admin($db, $actor);

            return;
        }
        // A System context without an initiator is reserved for trusted internal commands.
        if ($actor->initiatingCustomerId === null && $actor->initiatingAccountId === null) {
            return;
        }
        if ($actor->initiatingCustomerId !== $customerId || $actor->initiatingAccountId === null
            || ! $db->table('auth_accounts')->where('id', $actor->initiatingAccountId)->where('customer_id', $customerId)
                ->whereNull('disabled_at')->exists()
            || ! $db->table('customers')->where('id', $customerId)->whereNotNull('registered_at')->exists()) {
            throw new ApplicationError('forbidden');
        }
    }
}
