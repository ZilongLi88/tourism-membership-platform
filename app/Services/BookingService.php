<?php

namespace App\Services;

use App\Enums\AuditActorKind;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingMembershipContext;
use App\Support\Bookings\BookingPricing;
use App\Support\Bookings\BookingRecords;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Bookings\GuestIdentityConflict;
use App\Support\Bookings\PricingReviewFingerprint;
use App\Support\Financial\FinancialLockSet;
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
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final readonly class BookingService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access, private PostgresLocks $locks,
        private BookingRecords $records, private ReferralService $referrals, private LittleSunService $suns, private BookingPricing $pricing, private SettingsService $settings, private GuestIdentityConflict $guestConflicts) {}

    public function create(OperationContext $operation, BookingRequest $command): stdClass
    {
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, $command->json());
        $referralIds = array_map(fn () => new OperationIds, $command->referrals);

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($command, $ids, $input, $referralIds): stdClass {
            $db = $scope->connection;
            $identities = [];
            foreach ([$command->booker, ...array_map(fn ($p) => $p->traveler, $command->participants)] as $identity) {
                if (isset($identities[$identity->id])) {
                    $identities[$identity->id]->json()->assertSame($identity->json());
                }
                $identities[$identity->id] = $identity;
            }
            $this->locks->operation($scope, 'booking.created', ['booking:'.$command->id,
                ...array_map(fn (BookingIdentity $i) => 'identity:'.$i->id, array_values($identities))], $command->redemption !== null);
            if ($command->calculated) {
                $this->settings->lockVipDiscount($scope);
            }

            $this->authorizeCreate($scope, $command);
            if ($replay = $this->evidence->replay($scope, SourceType::Booking, $command->id, 'booking.created', $input)) {
                return $replay;
            }
            if ($db->table('bookings')->where('id', $command->id)->exists()) {
                throw new ApplicationError('idempotency_conflict');
            }
            // Replay has already returned. Check all declarations against external rows before
            // inserting any, so intentional repeated names within this command remain valid.
            $names = array_values(array_map(fn ($i) => $i->name, array_filter($identities, fn ($i) => $i->newGuest)));
            $this->guestConflicts->lock($scope, $names);
            if ($command->recheckDeclaredGuests && $this->guestConflicts->conflicts($db, $names) !== []) {
                throw new ApplicationError('identity_requires_review');
            }
            foreach ($identities as $identity) {
                if ($identity->newGuest) {
                    if ($db->table('customers')->where('id', $identity->id)->exists()) {
                        throw new ApplicationError('identity_requires_review');
                    }
                    $db->table('customers')->insert(['id' => $identity->id, 'display_name' => $identity->name, 'phone' => $identity->phone]);
                }
            }
            $owners = array_keys($identities);
            if ($command->redemption !== null) {
                $owners[] = $command->redemption->ownerId;
            }
            foreach ($command->referrals as $referral) {
                $owners[] = $referral->customerId;
                $owners[] = $referral->referrerId;
            }
            $context = FinancialLockSet::forNewBooking($scope, $this->locks, $command->id, $command->departureId, $owners);
            $this->authorizeCreate($scope, $command);
            foreach ($identities as $identity) {
                $row = $this->records->row($scope, 'customers', $identity->id);
                if (IdentityName::normalize($row->display_name) !== $identity->name
                    || ($row->phone === null ? null : PhoneNumber::parse($row->phone)->e164) !== $identity->phone) {
                    throw new ApplicationError('identity_requires_review');
                }
            }
            $departure = $this->records->row($scope, 'departures', $command->departureId);
            $this->records->beforeStart($scope, $departure);
            if ($departure->status !== 'Published' || $departure->capacity === null || $departure->capacity <= 0) {
                throw new ApplicationError('departure_not_bookable');
            }
            if ($this->records->occupied($scope, $departure->id) + count($command->participants) > $departure->capacity) {
                throw new ApplicationError('departure_full');
            }
            $now = $scope->operation->clock->now()->utc();
            $membershipContext = $command->calculated ? BookingMembershipContext::forBooking($scope, $command) : null;
            $captured = [];
            foreach ($command->participants as $p) {
                $price = $p instanceof BookingTraveler
                    ? $this->pricing->capture($scope, $departure, $p->traveler->id, $now, $membershipContext)
                    : ['tour_fee_amount' => $p->tourFee, 'ticket_fee_amount' => $p->ticketFee, 'cash_amount' => $p->cash];
                $captured[$p->id] = (object) $price;
            }
            if ($command->reviewedPricingFingerprint !== null
                && ! hash_equals($command->reviewedPricingFingerprint, PricingReviewFingerprint::from($command, $captured))) {
                throw new ApplicationError('pricing_review_changed');
            }
            // Compare after authoritative locked calculation, before any Booking/Participant insert.
            $db->table('bookings')->insert(['id' => $command->id, 'departure_id' => $departure->id, 'booker_customer_id' => $command->booker->id,
                'status' => 'Pending', 'created_at' => $now, 'updated_at' => $now]);
            foreach ($command->participants as $p) {
                $price = (array) $captured[$p->id];
                $db->table('booking_participants')->insert(['id' => $p->id, 'booking_id' => $command->id, 'customer_id' => $p->traveler->id,
                    'participant_identity_snapshot' => $p->traveler->name, 'travel_status' => 'Booked', 'status_recorded_at' => $now,
                    // Preserve the same instant used to select microsecond-precision setting provenance.
                    'status_recorded_by' => $scope->operation->actor->operatorId, 'suns_used_total' => 0, 'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => $now->format('Y-m-d H:i:s.uP'), 'currency' => 'NZD'] + $price);
            }
            foreach ($command->referrals as $index => $referral) {
                $this->referrals->establishInTransaction($scope, $context, $referral, $referralIds[$index]);
            }
            if ($command->redemption !== null) {
                $this->suns->redeemInTransaction($scope, $context, $command->redemption, $ids);
            }
            foreach ($command->participants as $p) {
                $saved = $this->records->row($scope, 'booking_participants', $p->id);
                if ($saved->suns_used_total !== ($p instanceof BookingTraveler ? 0 : $p->suns) || $saved->sun_discount_amount_total !== ($p instanceof BookingTraveler ? '0.00' : $p->sunDiscount)) {
                    throw new ApplicationError('quote_allocation_conflict');
                }
            }

            return $this->records->finish($scope, $ids, new SourceReference(SourceType::Booking, $command->id), 'booking.created',
                'Explicit booking and approved participant quotes', $input,
                new JsonObject((object) (['booking_id' => $command->id, 'participant_ids' => array_map(fn ($p) => $p->id, $command->participants), 'status' => 'Pending'] + ($command->calculated ? ['pricing_rule' => 'global-vip-v1', 'pricing' => (object) $captured] : []))),
                array_keys($identities));
        });
    }

    public function confirm(OperationContext $operation, string $bookingId, string $reason): stdClass
    {
        return $this->transition($operation, $bookingId, null, 'booking.confirmed', $reason);
    }

    public function cancelBooking(OperationContext $operation, string $bookingId, string $reason): stdClass
    {
        return $this->transition($operation, $bookingId, null, 'booking.cancelled', $reason);
    }

    public function cancelParticipant(OperationContext $operation, string $participantId, string $reason): stdClass
    {
        return $this->transition($operation, null, $participantId, 'participant.cancelled', $reason);
    }

    private function transition(OperationContext $operation, ?string $bookingId, ?string $participantId, string $action, string $reason): stdClass
    {
        if (! Str::isUuid($bookingId ?? $participantId ?? '') || trim($reason) === '') {
            throw new InvalidArgumentException('Explicit target and reason are required.');
        }
        $ids = new OperationIds;

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($bookingId, $participantId, $action, $reason, $ids): stdClass {
            $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->operation($scope, $action, []);
            if ($participantId !== null) {
                $bookingId = $this->records->row($scope, 'booking_participants', $participantId)->booking_id;
            }
            $booking = $this->records->row($scope, 'bookings', $bookingId);
            $this->records->lockDeparture($scope, $booking->departure_id, $booking->id);

            return $this->transitionInTransaction($scope, $booking->id, $participantId, $action, $reason, $ids);
        });
    }

    /** Only the owning Tour cancellation calls this after acquiring the complete context. */
    public function cancelInTransaction(TransactionScope $scope, string $bookingId, string $reason, OperationIds $ids): stdClass
    {
        return $this->transitionInTransaction($scope, $bookingId, null, 'booking.cancelled', $reason, $ids);
    }

    private function transitionInTransaction(TransactionScope $scope, string $bookingId, ?string $participantId, string $action, string $reason, OperationIds $ids): stdClass
    {
        $this->evidence->assertScope($scope);
        $operator = $this->access->admin($scope->connection, $scope->operation->actor);
        $target = new SourceReference($participantId === null ? SourceType::Booking : SourceType::BookingParticipant, $participantId ?? $bookingId);
        $input = $this->evidence->input($scope->operation, new JsonObject((object) ['booking_id' => $bookingId, 'participant_id' => $participantId, 'reason' => $reason]));
        if ($replay = $this->evidence->replay($scope, $target->type, $target->id, $action, $input)) {
            return $replay;
        }
        $booking = $this->records->row($scope, 'bookings', $bookingId);
        $this->records->beforeStart($scope, $this->records->row($scope, 'departures', $booking->departure_id));
        if (! in_array($booking->status, $action === 'booking.confirmed' ? ['Pending'] : ['Pending', 'Confirmed'], true)) {
            throw new ApplicationError('invalid_booking_state');
        }
        $db = $scope->connection;
        $participants = $db->table('booking_participants')->where('booking_id', $bookingId)
            ->when($participantId !== null, fn ($q) => $q->where('id', $participantId))->orderBy('id')->get();
        if ($participantId !== null && ($participants->count() !== 1 || $participants->first()->travel_status !== 'Booked')) {
            throw new ApplicationError('invalid_participant_state');
        }
        foreach ($participants as $participant) {
            if (! in_array($participant->travel_status, ['Booked', 'Cancelled'], true)) {
                throw new ApplicationError('invalid_participant_state');
            }
        }
        $now = $scope->operation->clock->now()->utc();
        $status = $action === 'booking.confirmed' ? 'Confirmed' : 'Cancelled';
        if ($participantId === null) {
            $db->table('bookings')->where('id', $bookingId)->update(['status' => $status, $status === 'Confirmed' ? 'confirmed_at' : 'cancelled_at' => $now, 'updated_at' => $now]);
        }
        if ($status === 'Cancelled') {
            $db->table('booking_participants')->whereIn('id', $participants->pluck('id')->all())->where('travel_status', 'Booked')
                ->update(['travel_status' => 'Cancelled', 'status_recorded_at' => $now, 'status_recorded_by' => $operator, 'updated_at' => $now]);
        }

        return $this->records->finish($scope, $ids, $target, $action, $reason, $input,
            new JsonObject((object) ['booking_id' => $bookingId, 'participant_id' => $participantId, 'status' => $status]),
            [$booking->booker_customer_id, ...$participants->pluck('customer_id')->all()], $status);
    }

    private function authorizeCreate(TransactionScope $scope, BookingRequest $command): void
    {
        $actor = $scope->operation->actor;
        if ($actor->kind === AuditActorKind::Operator || $actor->initiatingCustomerId !== null || $actor->initiatingAccountId !== null) {
            $this->access->customer($scope->connection, $actor, $command->booker->id);
        } elseif ($command->guestSessionDigest === null) {
            throw new ApplicationError('guest_session_required');
        }
    }
}
