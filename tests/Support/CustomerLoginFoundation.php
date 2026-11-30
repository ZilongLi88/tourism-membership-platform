<?php

namespace Tests\Support;

use App\Models\AuthAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class CustomerLoginFoundation
{
    /** @param array<string, mixed> $customer @param array<string, mixed> $account */
    public static function account(array $customer = [], array $account = []): AuthAccount
    {
        $id = (string) Str::uuid();
        DB::table('customers')->insert(array_replace([
            'id' => $id, 'display_name' => 'Jane Smith', 'date_of_birth' => '1990-02-03',
            'phone' => '+64211234567', 'phone_verified_at' => now(), 'registered_at' => now(),
            'member_status' => 'Inactive', 'registration_source' => 'verified',
        ], $customer));
        $aid = (string) Str::uuid();
        DB::table('auth_accounts')->insert(array_replace([
            'id' => $aid, 'customer_id' => $id, 'password' => Hash::make(' exact-password '),
        ], $account));

        return AuthAccount::query()->findOrFail($aid);
    }

    /** @return array{name: string, date_of_birth: string, password: string} */
    public static function input(): array
    {
        return ['name' => 'Jane Smith', 'date_of_birth' => '1990-02-03', 'password' => ' exact-password '];
    }
}
