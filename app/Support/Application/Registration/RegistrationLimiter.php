<?php

namespace App\Support\Application\Registration;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class RegistrationLimiter
{
    public function attempt(Request $request, string $action, string $identity = ''): void
    {
        $seconds = match ($action) {
            'send' => 3600, 'verify' => 600, default => 60
        };
        foreach (['identity' => $identity, 'ip' => $request->ip() ?? ''] as $kind => $value) {
            $key = 'registration:'.$action.':'.$kind.':'.hash_hmac('sha256', $value, (string) config('app.key'));
            $limit = (int) config('registration.'.$action.($kind === 'ip' ? '_ip' : '').'_attempts');
            if (RateLimiter::tooManyAttempts($key, max(1, $limit))) {
                throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)));
            }
            RateLimiter::hit($key, $seconds);
        }
    }
}
