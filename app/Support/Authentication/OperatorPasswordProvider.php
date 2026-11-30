<?php

namespace App\Support\Authentication;

use App\Models\AuthAccount;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/** Only the email reset broker uses this provider; the session provider stays unchanged. */
final class OperatorPasswordProvider extends EloquentUserProvider
{
    /** @param array<string, mixed> $credentials */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        $email = $credentials['email'] ?? null;
        if (! is_string($email)) {
            return null;
        }

        return AuthAccount::query()->whereNotNull('operator_id')->whereNull('disabled_at')->where('email', strtolower(trim($email)))->first();
    }
}
