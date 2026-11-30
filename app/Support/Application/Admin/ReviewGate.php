<?php

namespace App\Support\Application\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class ReviewGate
{
    public function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('admin-review.enabled') && strlen((string) config('authentication-proofs.key')) >= 32;
    }

    public function available(): void
    {
        if (! $this->enabled()) {
            throw new ServiceUnavailableHttpException;
        }
    }

    public function attempt(Request $request): void
    {
        $this->available();
        $key = 'a6-review:'.hash_hmac('sha256', $request->ip() ?? '', (string) config('app.key'));
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('admin-review.request_attempts')))) {
            throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)));
        }
        RateLimiter::hit($key, 60);
    }
}
