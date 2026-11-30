<?php

namespace Tests\Support;

use App\Models\AuthAccount;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ApplicationFoundation
{
    /** @param array<string, mixed> $attributes */
    public static function account(string $type = 'customer', array $attributes = []): AuthAccount
    {
        $owner = (string) Str::uuid();
        if ($type === 'customer') {
            DB::table('customers')->insert(['id' => $owner, 'display_name' => 'Foundation Customer', 'registered_at' => now(), 'member_status' => 'Inactive', 'registration_source' => 'verified']);
        } else {
            DB::table('operators')->insert(['id' => $owner, 'display_name' => 'Foundation Operator', 'role_reference' => 'Admin']);
        }
        $id = (string) Str::uuid();
        DB::table('auth_accounts')->insert(array_replace([
            'id' => $id, $type.'_id' => $owner, 'password' => 'test-only-unused-hash',
        ], $type === 'operator' ? ['email' => $id.'@example.test', 'email_verified_at' => now()] : [], $attributes));

        return AuthAccount::query()->findOrFail($id);
    }

    /** @param array<string, mixed> $input */
    public static function request(array $input = []): Request
    {
        $request = Request::create('/member/foundation', 'POST', $input);
        $session = app('session.store');
        $session->start();
        $request->setLaravelSession($session);

        return $request;
    }
}

/** Keep actual web protection enabled even in the test environment. */
final class EnforcedFoundationCsrf extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
