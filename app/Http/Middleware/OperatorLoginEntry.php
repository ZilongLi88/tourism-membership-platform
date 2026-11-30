<?php

namespace App\Http\Middleware;

use App\Support\Application\Authentication\OperatorLoginLimiter;
use App\Support\Application\AuthorizationBoundary;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class OperatorLoginEntry
{
    public function __construct(private PrincipalResolver $principals, private AuthorizationBoundary $authorization, private OperatorLoginLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $principal = $this->principals->resolve($request);
        if ($principal !== null) {
            abort_unless($principal->type === PrincipalType::Operator && $principal->operatorEmailVerified, 403);
            $this->authorization->adminCapability($request)->authorize();

            return redirect('/admin', $request->isMethod('GET') ? 302 : 303);
        }
        if ($request->isMethod('POST')) {
            $this->limiter->attempt($request);
        }

        return $next($request);
    }
}
