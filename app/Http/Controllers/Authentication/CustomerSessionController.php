<?php

namespace App\Http\Controllers\Authentication;

use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerSessionController
{
    public function home(): Response
    {
        // Member middleware and auth.session have already checked the session.
        return Inertia::render('Member/home');
    }

    public function destroy(Request $request, PrincipalResolver $principals): RedirectResponse
    {
        $principal = $principals->resolve($request);
        abort_if($principal !== null && $principal->type !== PrincipalType::Customer, 403);

        // Same guard lifecycle as A1; input never selects the account to log out.
        try {
            if ($principal !== null) {
                Auth::guard('web')->logout();
            }
        } finally {
            // Clears continuation, intended destination and password-session evidence too.
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Auth::forgetGuards();
        }

        return redirect('/login', 303);
    }
}
