<?php

namespace App\Support\Bookings;

use App\Services\NotificationService;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use stdClass;

/** Shared persistence mechanics, not pricing, refund or eligibility policy. */
final readonly class BookingRecords
{
    public function __construct(private PostgresLocks $locks, private AuditWriter $audit, private NotificationService $notifications) {}

    public function row(TransactionScope $scope, string $table, string $id): stdClass
    {
        return $scope->connection->table($table)->where('id', $id)->first() ?? throw new ApplicationError('record_not_found');
    }

    /** Locks existing travel context; retries discovery instead of acquiring new owners after Departure. */
    public function lockDeparture(TransactionScope $scope, string $departure, ?string $booking = null): stdClass
    {
        $db = $scope->connection;
        $discover = function () use ($db, $departure, $booking): array {
            $bookings = $db->table('bookings')->where('departure_id', $departure)->when($booking !== null, fn ($q) => $q->where('id', $booking))->orderBy('id')->get();
            $participants = $db->table('booking_participants')->whereIn('booking_id', $bookings->pluck('id')->all())->orderBy('id')->get();
            $customers = array_values(array_unique([...$bookings->pluck('booker_customer_id')->all(), ...$participants->pluck('customer_id')->all()]));
            sort($customers);

            return [$bookings->pluck('id')->all(), $participants->pluck('id')->all(), $customers];
        };
        $before = $discover();
        $this->locks->customers($scope, $before[2]);
        $scope->enterLockStage(3);
        $row = $db->table('departures')->where('id', $departure)->lockForUpdate()->first() ?? throw new ApplicationError('departure_not_found');
        $db->table('bookings')->whereIn('id', $before[0])->orderBy('id')->lockForUpdate()->get();
        $db->table('booking_participants')->whereIn('id', $before[1])->orderBy('id')->lockForUpdate()->get();
        if ($before !== $discover()) {
            $db->statement("DO $$ BEGIN RAISE EXCEPTION 'Booking context changed during discovery' USING ERRCODE='40001'; END $$");
        }

        return $row;
    }

    public function occupied(TransactionScope $scope, string $departure): int
    {
        $scope->assertActive();

        return $scope->connection->table('booking_participants as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->where('b.departure_id', $departure)->whereIn('b.status', ['Pending', 'Confirmed'])->where('p.travel_status', 'Booked')->count();
    }

    public function beforeStart(TransactionScope $scope, stdClass $departure): void
    {
        if (! in_array($departure->status, ['Draft', 'Published'], true) || CarbonImmutable::parse($departure->starts_at) <= $scope->operation->clock->now()) {
            throw new ApplicationError('invalid_departure_state');
        }
    }

    /** @param list<string> $recipients */
    public function finish(TransactionScope $scope, OperationIds $ids, SourceReference $target, string $action, string $reason,
        JsonObject $input, JsonObject $result, array $recipients = [], ?string $status = null, ?CarbonImmutable $performedAt = null): stdClass
    {
        // Top-level status is the canonical cancellation evidence consumed by S2/S3 guards.
        $after = (object) ['request' => $input->object(), 'result' => $result->object()];
        if ($status !== null) {
            $after->{$target->type === SourceType::BookingParticipant ? 'travel_status' : 'status'} = $status;
        }
        $this->audit->recordInTransaction($scope, $ids->for($action.':'.$target->id), $target, $action, $reason, after: new JsonObject($after), performedAt: $performedAt);
        foreach (array_unique($recipients) as $customer) {
            $this->notifications->recordInTransaction($scope, new NotificationMessage($target,
                $action.':'.hash('sha256', $scope->operation->operationKey), $customer, $action,
                new JsonObject((object) ['channel' => 'in_app', 'source_id' => $target->id])));
        }

        return $result->object();
    }
}
