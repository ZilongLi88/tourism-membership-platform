<?php

namespace App\Support\Application\Authentication;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class OperatorLoginLimiter
{
    /** @return array{identifier: string, ip: string} */
    public function keys(Request $request): array
    {
        $secret = config('app.key');
        if (! is_string($secret) || $secret === '') {
            throw new LogicException('Application key is required.');
        }
        $ip = $request->ip() ?? '';
        $email = OperatorLoginInput::email($request->input('email')) ?? '';

        return [
            'identifier' => 'operator-login:identifier:'.hash_hmac('sha256', $email."\0".$ip, $secret),
            'ip' => 'operator-login:ip:'.hash_hmac('sha256', $ip, $secret),
        ];
    }

    public function attempt(Request $request): void
    {
        $keys = $this->keys($request);
        $decay = max(1, (int) config('operator-login.decay_seconds'));
        foreach ($keys as $kind => $key) {
            if (RateLimiter::tooManyAttempts($key, max(1, (int) config('operator-login.'.$kind.'_attempts')))) {
                throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)));
            }
        }
        foreach ($keys as $key) {
            RateLimiter::hit($key, $decay);
        }
    }

    public function succeeded(Request $request): void
    {
        // A successful credential must not reset the cross-identifier IP budget.
        RateLimiter::clear($this->keys($request)['identifier']);
    }
}
