<?php

namespace App\Support\Application\Authentication;

use App\Support\Authentication\IdentityName;
use App\Support\Services\BusinessDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final readonly class CustomerLoginLimiter
{
    public function __construct(private CustomerLoginFlow $flows) {}

    /** @return array{identifier: string, ip: string} */
    public function keys(Request $request): array
    {
        $secret = config('app.key');
        if (! is_string($secret) || $secret === '') {
            throw new LogicException('Application key is required.');
        }
        $identity = '';
        if ($request->path() === 'login/disambiguate') {
            $flow = $this->flows->current($request);
            if ($flow !== null) {
                $identity = $flow['name']."\0".$flow['dob'];
            }
        } else {
            $name = $request->input('name');
            $dob = $request->input('date_of_birth');
            if (is_string($name) && is_string($dob)) {
                try {
                    $identity = IdentityName::normalize($name)."\0".BusinessDate::parse($dob)->value;
                } catch (InvalidArgumentException) {
                    // Malformed requests still consume aggregate and invalid-input budgets.
                }
            }
        }
        $ip = $request->ip() ?? '';

        return [
            'identifier' => 'customer-login:identifier:'.hash_hmac('sha256', $identity."\0".$ip, $secret),
            'ip' => 'customer-login:ip:'.hash_hmac('sha256', $ip, $secret),
        ];
    }

    public function attempt(Request $request): void
    {
        $keys = $this->keys($request);
        foreach ($keys as $kind => $key) {
            if (RateLimiter::tooManyAttempts($key, max(1, (int) config('customer-login.'.$kind.'_attempts')))) {
                throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)));
            }
        }
        foreach ($keys as $key) {
            RateLimiter::hit($key, max(1, (int) config('customer-login.decay_seconds')));
        }
        // Preserve the exact pre-login key through session regeneration/flow removal.
        $request->attributes->set('_customer_login_identifier_key', $keys['identifier']);
    }

    public function succeeded(Request $request): void
    {
        $key = $request->attributes->get('_customer_login_identifier_key');
        if (is_string($key)) {
            RateLimiter::clear($key);
        }
    }
}
