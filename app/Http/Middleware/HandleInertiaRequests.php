<?php

namespace App\Http\Middleware;

use App\Support\Application\InertiaFoundation;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'applicationError' => fn () => $request->hasSession() ? $request->session()->get('application_error') : null,
            'auth' => fn () => app(InertiaFoundation::class)->auth($request),
            'navigation' => function () use ($request): array {
                $auth = app(InertiaFoundation::class)->auth($request);

                return [
                    'catalog' => route('public.tours.index', [], false),
                    'memberHome' => $auth['authenticated'] && $auth['principal']['type'] === 'customer'
                        ? route('member.home', [], false) : null,
                ];
            },
            'status' => fn () => app(InertiaFoundation::class)->status($request),
        ];
    }
}
