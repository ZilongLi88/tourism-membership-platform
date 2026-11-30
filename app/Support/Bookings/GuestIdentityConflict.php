<?php

namespace App\Support\Bookings;

use App\Support\Authentication\IdentityName;
use App\Support\Services\TransactionScope;
use Illuminate\Database\Connection;

/** Exact-name review signal only. Never resolves or links an existing Customer. */
final class GuestIdentityConflict
{
    /** All Customer name writers take these sorted transaction locks before Customer row locks.
     * @param list<string> $names */
    public function lock(TransactionScope $scope, array $names): void
    {
        $scope->assertActive();
        $keys = array_unique(array_map(fn (string $name) => 'tourism.customer.declared-name:'.hash('sha256', IdentityName::normalize($name)), $names));
        sort($keys);
        foreach ($keys as $key) {
            $scope->connection->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }

    /** @param list<string> $names
     * @return list<string> */
    public function conflicts(Connection $db, array $names): array
    {
        if ($names === []) {
            return [];
        }
        $names = array_unique(array_map(IdentityName::normalize(...), $names));

        return $db->table('customers')->whereIn($db->raw('(normalize(btrim(display_name), NFC) COLLATE "C")'), $names)
            ->selectRaw('DISTINCT normalize(btrim(display_name), NFC) AS name')->pluck('name')->all();
    }
}
