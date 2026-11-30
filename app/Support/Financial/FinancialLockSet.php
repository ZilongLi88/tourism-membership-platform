<?php

namespace App\Support\Financial;

use App\Support\Services\ApplicationError;
use App\Support\Services\PostgresLocks;
use App\Support\Services\TransactionScope;
use Illuminate\Support\Str;
use LogicException;

/** Proof of this transaction's complete ordered context; never reusable across retries. */
final readonly class FinancialLockSet
{
    /**
     * @param list<string> $bookings
     * @param list<string> $customers
     * @param list<string> $roots */
    private function __construct(private TransactionScope $scope, private array $bookings, private array $customers, private array $roots) {}

    /**
     * @param list<string> $bookings
     * @param list<string> $owners
     * @param list<string> $roots
     * @param list<string> $sources */
    public static function acquire(TransactionScope $scope, PostgresLocks $locks, array $bookings, array $owners, array $roots = [], ?string $action = null, array $sources = []): self
    {
        foreach (array_merge($bookings, $owners, $roots) as $id) {
            if (! Str::isUuid($id)) {
                throw new \InvalidArgumentException('Financial lock identities must be UUIDs.');
            }
        }
        $bookings = self::sorted($bookings);
        $roots = self::sorted($roots);
        if ($action === null) {
            $locks->sunValue($scope);
        } else {
            $locks->operation($scope, $action, $sources, financial: true);
        }
        $db = $scope->connection;
        $before = $db->table('bookings')->whereIn('id', $bookings)->orderBy('id')->get();
        if ($before->count() !== count($bookings)) {
            throw new ApplicationError('booking_not_found');
        }
        $discover = fn (): array => self::sorted(array_merge($owners,
            $db->table('bookings')->whereIn('id', $bookings)->pluck('booker_customer_id')->all(),
            $db->table('booking_participants')->whereIn('booking_id', $bookings)->pluck('customer_id')->all(),
            $db->table('referral_relationships')->whereIn('id', $roots)->pluck('referred_customer_id')->all()));
        $customers = $discover();
        $locks->customers($scope, $customers);
        $scope->enterLockStage(3);
        $db->table('departures')->whereIn('id', $before->pluck('departure_id')->all())->orderBy('id')->lockForUpdate()->get();
        $after = $db->table('bookings')->whereIn('id', $bookings)->orderBy('id')->lockForUpdate()->get();
        if ($before->pluck('departure_id', 'id')->all() !== $after->pluck('departure_id', 'id')->all() || $discover() !== $customers) {
            $db->statement("DO $$ BEGIN RAISE EXCEPTION 'Financial context changed during discovery' USING ERRCODE='40001'; END $$");
        }
        $db->table('booking_participants')->whereIn('booking_id', $bookings)->orderBy('id')->lockForUpdate()->get();
        foreach ($roots as $root) {
            $history = $db->table('referral_relationship_history')->where('relationship_id', $root)->orderBy('version')->first();
            if ($history === null) {
                throw new ApplicationError('referral_source_not_found');
            }
            $referred = $db->table('referral_relationships')->where('id', $root)->value('referred_customer_id');
            // This reviewed helper can lock immutable roots; runtime cannot SELECT FOR UPDATE them directly.
            // NULL participant avoids discovering any new travel context after ordered acquisition.
            $db->select('SELECT public.lock_referral_context(NULL::uuid, ?::uuid, NULL::uuid, ?::uuid)', [$referred, $history->id]);
        }

        return new self($scope, $bookings, $customers, $roots);
    }

    /** New-booking path: caller has acquired stage-one source/value locks and inserted explicit Guest identities.
     * @param list<string> $customers */
    public static function forNewBooking(TransactionScope $scope, PostgresLocks $locks, string $booking, string $departure, array $customers): self
    {
        if (! Str::isUuid($booking) || ! Str::isUuid($departure)) {
            throw new \InvalidArgumentException('Invalid new booking lock context.');
        }
        if ($scope->connection->table('bookings')->where('id', $booking)->exists()) {
            throw new ApplicationError('new_booking_context_required');
        }
        $customers = self::sorted($customers);
        $locks->customers($scope, $customers);
        $scope->enterLockStage(3);
        if ($scope->connection->table('departures')->where('id', $departure)->lockForUpdate()->first() === null) {
            throw new ApplicationError('departure_not_found');
        }

        return new self($scope, [strtolower($booking)], $customers, []);
    }

    public function assertContains(TransactionScope $scope, string $booking, string $owner, ?string $root = null): void
    {
        $scope->assertActive();
        if ($scope !== $this->scope || ! in_array(strtolower($booking), $this->bookings, true)
            || ! in_array(strtolower($owner), $this->customers, true) || ($root !== null && ! in_array(strtolower($root), $this->roots, true))) {
            throw new LogicException('Restart the owning transaction with the complete financial lock set.');
        }
        $current = $scope->connection->table('booking_participants')->where('booking_id', $booking)->pluck('customer_id')->all();
        if (array_diff($current, $this->customers) !== []) {
            throw new LogicException('Financial context expanded after acquisition.');
        }
    }

    /**
     * @param list<string> $ids
     * @return list<string> */
    private static function sorted(array $ids): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        sort($ids);

        return $ids;
    }
}
