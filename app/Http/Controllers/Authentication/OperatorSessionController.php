<?php

namespace App\Http\Controllers\Authentication;

use App\Support\Application\AuthorizationBoundary;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class OperatorSessionController
{
    public function home(Request $request, AuthorizationBoundary $authorization): Response
    {
        $authorization->adminCapability($request)->authorize();

        return Inertia::render('Admin/home');
    }

    public function destroy(Request $request, PrincipalResolver $principals): RedirectResponse
    {
        $principal = $principals->resolve($request);
        abort_if($principal !== null && $principal->type !== PrincipalType::Operator, 403);

        // Ownership only: changed role/verification must not trap an Operator session.
        try {
            if ($principal !== null) {
                Auth::guard('web')->logout();
            }
        } finally {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Auth::forgetGuards();
        }

        return redirect('/admin/login', 303);
    }
}
