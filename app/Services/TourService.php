<?php

namespace App\Services;

use App\Support\Bookings\BookingRecords;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\ExactNumbers;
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
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final readonly class TourService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access, private PostgresLocks $locks,
        private BookingRecords $records, private BookingService $bookings) {}

    public function createTour(OperationContext $operation, string $id, string $title, ?string $description = null): stdClass
    {
        return $this->catalog($operation, SourceType::Tour, $id, 'tour.created', $this->fields(SourceType::Tour, ['title' => $title, 'description' => $description]), true);
    }

    /** Only explicit prospective catalog edits; no rescheduling or participant repricing.
     * @param array<string, mixed> $changes */
    public function amendCatalog(OperationContext $operation, SourceType $type, string $id, array $changes): stdClass
    {
        return $this->catalog($operation, $type, $id, 'catalog.amended', $this->fields($type, $changes), false);
    }

    public function createDeparture(OperationContext $operation, string $id, string $tourId, CarbonImmutable $startsAt, CarbonImmutable $endsAt,
        mixed $capacity = null, mixed $tourFee = null, mixed $ticketFee = null, mixed $boatFerry = null): stdClass
    {
        if (! Str::isUuid($tourId) || $endsAt < $startsAt) {
            throw new InvalidArgumentException('Valid Tour and chronological departure instants are required.');
        }
        $values = $this->fields(SourceType::Departure, ['capacity' => $capacity, 'tour_fee_amount' => $tourFee, 'ticket_fee_amount' => $ticketFee] + ($boatFerry === null ? [] : ['boat_ferry_amount' => $boatFerry]));
        $values += ['tour_id' => strtolower($tourId), 'starts_at' => $startsAt->utc()->format('Y-m-d H:i:s.uP'), 'ends_at' => $endsAt->utc()->format('Y-m-d H:i:s.uP'),
            'start_date' => BusinessDate::fromInstant($startsAt)->value, 'end_date' => BusinessDate::fromInstant($endsAt)->value, 'status' => 'Draft'];

        return $this->catalog($operation, SourceType::Departure, $id, 'departure.created', $values, true);
    }

    public function publishDeparture(OperationContext $operation, string $id): stdClass
    {
        return $this->departureTransition($operation, $id, false, 'Explicit departure publication');
    }

    public function cancelDeparture(OperationContext $operation, string $id, string $reason): stdClass
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Cancellation reason is required.');
        }

        return $this->departureTransition($operation, $id, true, $reason);
    }

    /** @param array<string, mixed> $values */
    private function catalog(OperationContext $operation, SourceType $type, string $id, string $action, array $values, bool $create): stdClass
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Stable catalog identity is required.');
        }
        $id = strtolower($id);
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['id' => $id, 'type' => $type->value, 'values' => (object) $values]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($type, $id, $action, $values, $create, $ids, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $this->locks->operation($scope, $action, [$type->value.':'.$id]);
            if (! $create) {
                if ($type === SourceType::Departure) {
                    $this->records->lockDeparture($scope, $id);
                } else {
                    $db->table('tours')->where('id', $id)->lockForUpdate()->first();
                }
            }
            $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, $type, $id, $action, $input)) {
                return $replay;
            }
            $recipients = [];
            if ($create) {
                if ($db->table($type->table())->where('id', $id)->exists()) {
                    throw new ApplicationError('idempotency_conflict');
                }
                if ($type === SourceType::Departure) {
                    $this->records->row($scope, 'tours', $values['tour_id']);
                }
                $db->table($type->table())->insert(['id' => $id] + $values);
            } else {
                $row = $this->records->row($scope, $type->table(), $id);
                if ($type === SourceType::Departure) {
                    $this->records->beforeStart($scope, $row);
                    if (array_key_exists('capacity', $values)) {
                        if ($row->status === 'Published' && ($values['capacity'] === null || $values['capacity'] <= 0)) {
                            throw new ApplicationError('positive_capacity_required');
                        }
                        if ($values['capacity'] !== null && $values['capacity'] < $this->records->occupied($scope, $id)) {
                            throw new ApplicationError('capacity_below_reservations');
                        }
                    }
                    $recipients = $this->recipients($scope, $id);
                }
                $db->table($type->table())->where('id', $id)->update($values + ['updated_at' => $scope->operation->clock->now()->utc()]);
            }

            return $this->records->finish($scope, $ids, new SourceReference($type, $id), $action, 'Explicit catalog operation', $input,
                new JsonObject((object) ['id' => $id, 'type' => $type->value]), $recipients);
        });
    }

    private function departureTransition(OperationContext $operation, string $id, bool $cancel, string $reason): stdClass
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Stable Departure identity is required.');
        }
        $id = strtolower($id);
        $ids = new OperationIds;
        $action = $cancel ? 'departure.cancelled' : 'departure.published';
        $input = $this->evidence->input($operation, new JsonObject((object) ['id' => $id, 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($id, $cancel, $reason, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $this->locks->operation($scope, $action, []);
            $departure = $this->records->lockDeparture($scope, $id);
            $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, SourceType::Departure, $id, $action, $input)) {
                return $replay;
            }
            $this->records->beforeStart($scope, $departure);
            if (! $cancel && ($departure->status !== 'Draft' || $departure->capacity === null || $departure->capacity <= 0)) {
                throw new ApplicationError('positive_capacity_draft_required');
            }
            if ($cancel) {
                foreach ($db->table('bookings')->where('departure_id', $id)->orderBy('id')->get() as $booking) {
                    if ($booking->status !== 'Cancelled') {
                        $this->bookings->cancelInTransaction($scope, $booking->id, $reason, $ids);
                    }
                }
            }
            $status = $cancel ? 'Cancelled' : 'Published';
            $db->table('departures')->where('id', $id)->update(['status' => $status, 'updated_at' => $scope->operation->clock->now()->utc()]);

            return $this->records->finish($scope, $ids, new SourceReference(SourceType::Departure, $id), $action, $reason, $input,
                new JsonObject((object) ['id' => $id, 'status' => $status]), $this->recipients($scope, $id), $status);
        });
    }

    /** @return list<string> */
    private function recipients(TransactionScope $scope, string $departure): array
    {
        $bookings = $scope->connection->table('bookings')->where('departure_id', $departure)->get();

        return array_values(array_unique([...$bookings->pluck('booker_customer_id')->all(),
            ...$scope->connection->table('booking_participants')->whereIn('booking_id', $bookings->pluck('id')->all())->pluck('customer_id')->all()]));
    }

    /** @param array<string, mixed> $values
     * @return array<string, mixed> */
    private function fields(SourceType $type, array $values): array
    {
        $allowed = match ($type) {
            SourceType::Tour => ['title', 'description'],
            SourceType::Departure => ['capacity', 'tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount'],
            default => throw new InvalidArgumentException('Unsupported catalog type.'),
        };
        if ($values === [] || array_diff(array_keys($values), $allowed) !== []) {
            throw new InvalidArgumentException('Unsupported catalog fields.');
        }
        foreach ($values as $field => $value) {
            if ($field === 'capacity') {
                if ($value !== null && (! is_int($value) || $value < 0)) {
                    throw new InvalidArgumentException('Capacity must be a nonnegative integer or NULL for Draft.');
                }
                if ($value !== null) {
                    ExactNumbers::suns($value);
                }
            } elseif (in_array($field, ['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount'], true)) {
                if ($value !== null) {
                    $values[$field] = ExactNumbers::money($value);
                    if (BigDecimal::of($values[$field])->isNegative()) {
                        throw new InvalidArgumentException('Catalog fees cannot be negative.');
                    }
                }
            } elseif (($value !== null && ! is_string($value)) || ($field === 'title' && (! is_string($value) || trim($value) === ''))) {
                throw new InvalidArgumentException('Valid catalog text is required.');
            }
        }

        return $values;
    }
}
