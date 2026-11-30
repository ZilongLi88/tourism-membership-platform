<?php

namespace App\Http\Middleware;

use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Application\Recovery\FakeRecoverySms;
use App\Support\Application\Recovery\RecoveryLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RecoveryEntry
{
    public function __construct(private PrincipalResolver $principals, private FakeRecoverySms $sms, private RecoveryLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $principal = $this->principals->resolve($request);
        if ($principal !== null) {
            abort_unless($principal->type === PrincipalType::Customer, 403);

            return redirect('/member/profile', $request->isMethod('GET') ? 302 : 303);
        }
        $this->sms->available();
        if ($request->isMethod('POST')) {
            $this->limiter->attempt($request, 'request', $request->ip() ?? '');
        }

        return $next($request);
    }
}
