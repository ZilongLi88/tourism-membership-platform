<?php

namespace App\Support\Authentication;

use App\Models\AuthAccount;
use Illuminate\Support\Facades\Hash;

/** One selected account only. Does not log in, reset passwords or provision Customers. */
final class AccountCredentials
{
    // Fixed valid cost-12 dummy hash; never generated per request and never an account password.
    private const DUMMY = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

    public function verify(IdentityLookupResult $selection, #[\SensitiveParameter] string $password): bool
    {
        $account = $selection->account === null ? null : AuthAccount::query()->enabled()->find($selection->account->getKey());
        if ($account === null) {
            Hash::check($password, self::DUMMY);

            return false;
        }

        return Hash::check($password, $account->getAuthPassword());
    }
}
