<?php

namespace App\Http\Middleware;

use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Application\Registration\FakeRegistrationSms;
use App\Support\Application\Registration\RegistrationLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RegistrationEntry
{
    public function __construct(private PrincipalResolver $principals, private FakeRegistrationSms $sms, private RegistrationLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $principal = $this->principals->resolve($request);
        if ($principal !== null) {
            abort_unless($principal->type === PrincipalType::Customer, 403);

            return redirect('/member', $request->isMethod('GET') ? 302 : 303);
        }
        $this->sms->available();
        // Bound malformed requests before validation too. No raw credential material in keys.
        if ($request->isMethod('POST')) {
            $this->limiter->attempt($request, 'request', $request->ip() ?? '');
        }

        return $next($request);
    }
}
