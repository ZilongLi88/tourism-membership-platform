<?php

namespace App\Http\Middleware;

use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequirePortal
{
    public function __construct(private PrincipalResolver $principals) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $portal): Response
    {
        if (! in_array($portal, ['member', 'admin'], true)) {
            throw new LogicException('Unknown portal middleware configuration.');
        }
        $principal = $this->principals->require($request);
        abort_unless($principal->portal() === $portal, 403);
        if ($principal->type === PrincipalType::Operator) {
            abort_unless($principal->operatorEmailVerified, 403);
        }

        // Portal association does not grant an action capability or bypass a Policy.
        return $next($request);
    }
}
