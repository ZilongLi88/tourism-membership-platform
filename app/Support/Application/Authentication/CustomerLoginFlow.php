<?php

namespace App\Support\Application\Authentication;

use Illuminate\Http\Request;

/** Session-local lookup context, never account authority or credential storage. */
final class CustomerLoginFlow
{
    private const KEY = 'customer_login_flow';

    public function issue(Request $request, string $name, string $dob): void
    {
        $request->session()->put(self::KEY, [
            'name' => $name, 'dob' => $dob, 'token' => bin2hex(random_bytes(32)),
            'session' => hash('sha256', $request->session()->getId()),
            'expires' => now()->timestamp + max(1, (int) config('customer-login.flow_seconds')),
            'attempts' => 0,
        ]);
    }

    /** @return array{name: string, dob: string, token: string, session: string, expires: int, attempts: int}|null */
    public function current(Request $request): ?array
    {
        $flow = $request->session()->get(self::KEY);
        if (! is_array($flow) || ! is_string($flow['name'] ?? null) || ! is_string($flow['dob'] ?? null)
            || ! is_string($flow['token'] ?? null) || ! is_string($flow['session'] ?? null)
            || ! is_int($flow['expires'] ?? null) || ! is_int($flow['attempts'] ?? null)
            || $flow['expires'] <= now()->timestamp
            || ! hash_equals($flow['session'], hash('sha256', $request->session()->getId()))) {
            $this->clear($request);

            return null;
        }

        return $flow;
    }

    /** @return array{name: string, dob: string} */
    public function consumeAttempt(Request $request): array
    {
        $flow = $this->current($request);
        $token = $request->input('continuation');
        if ($flow === null) {
            throw new InvalidCustomerLogin;
        }
        // Even invalid tokens consume this session's attempt budget.
        $attempts = $flow['attempts'] + 1;
        $request->session()->put(self::KEY.'.attempts', $attempts);
        if ($attempts > max(1, (int) config('customer-login.identifier_attempts'))
            || ! is_string($token) || ! hash_equals($flow['token'], $token)) {
            throw new InvalidCustomerLogin;
        }

        return ['name' => $flow['name'], 'dob' => $flow['dob']];
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }
}
