<?php

namespace App\Http\Middleware;

use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final readonly class BookingEntry
{
    public function __construct(private PrincipalResolver $principals) {}

    public function handle(Request $request, Closure $next): Response
    {
        $p = $this->principals->resolve($request);
        abort_if($p?->type === PrincipalType::Operator, 403);
        $member = $request->is('member/*');
        if ($member) {
            abort_unless($p?->type === PrincipalType::Customer, 403);
        } elseif ($p !== null) {
            if ($request->isMethod('GET') && $request->route('departure')) {
                return redirect('/member/departures/'.$request->route('departure').'/booking');
            }
            abort(403);
        }
        if (! $request->isMethod('GET') && ! $request->routeIs('*.confirm')) {
            $kind = $request->route('intent') ? 'check' : 'start';
            $key = 'booking-entry:'.$kind.':'.hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
            abort_if(RateLimiter::tooManyAttempts($key, (int) config('booking-entry.'.$kind.'_per_minute')), 429);
            RateLimiter::hit($key, 60);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
