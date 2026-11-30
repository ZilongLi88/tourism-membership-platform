<?php

namespace App\Http\Middleware;

use App\Support\Application\Admin\ReviewGate;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AssistedRecoveryEntry
{
    public function __construct(private PrincipalResolver $principals, private ReviewGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $p = $this->principals->resolve($request);
        if ($p !== null) {
            abort_unless($p->type === PrincipalType::Customer, 403);

            return redirect('/member/profile', $request->isMethod('GET') ? 302 : 303);
        }
        $this->gate->available();

        return $next($request);
    }
}
