<?php

namespace App\Http\Middleware;

use App\Support\Application\Authentication\CustomerLoginLimiter;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class CustomerLoginEntry
{
    public function __construct(private PrincipalResolver $principals, private CustomerLoginLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $principal = $this->principals->resolve($request);
        if ($principal !== null) {
            abort_unless($principal->type === PrincipalType::Customer, 403);

            return redirect('/member', $request->isMethod('GET') ? 302 : 303);
        }
        if ($request->isMethod('POST')) {
            $this->limiter->attempt($request);
        }

        return $next($request);
    }
}
