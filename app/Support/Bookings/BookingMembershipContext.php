<?php

namespace App\Support\Bookings;

use App\Enums\AuditActorKind;
use App\Support\Services\ApplicationError;
use App\Support\Services\ServiceAccess;
use App\Support\Services\TransactionScope;

/** Internal proof for pricing only, minted after workflow identity checks and locks.
 * BookingRequest contains server-resolved identities, never HTTP request hydration.
 */
final readonly class BookingMembershipContext
{
    private function __construct(private TransactionScope $scope, private BookingRequest $command) {}

    public static function forBooking(TransactionScope $scope, BookingRequest $command): self
    {
        $scope->assertActive();
        if (! $command->calculated) {
            throw new ApplicationError('forbidden');
        }
        $actor = $scope->operation->actor;
        if ($actor->kind === AuditActorKind::Operator || $actor->initiatingCustomerId !== null || $actor->initiatingAccountId !== null) {
            (new ServiceAccess)->customer($scope->connection, $actor, $command->booker->id);
        } elseif ($command->guestSessionDigest === null) {
            throw new ApplicationError('guest_session_required');
        }

        return new self($scope, $command);
    }

    public function traveler(TransactionScope $scope, string $customerId): BookingIdentity
    {
        $this->scope->assertActive();
        if ($scope !== $this->scope) {
            throw new ApplicationError('forbidden');
        }
        foreach ($this->command->participants as $participant) {
            if ($participant->traveler->id === $customerId) {
                return $participant->traveler;
            }
        }
        throw new ApplicationError('forbidden');
    }
}
