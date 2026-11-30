<?php

namespace App\Http\Controllers\Authentication;

use App\Http\Requests\OperatorLoginRequest;
use App\Support\Application\Authentication\OperatorLogin;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class OperatorLoginController
{
    public function create(): Response
    {
        return Inertia::render('Auth/operator-login');
    }

    public function store(OperatorLoginRequest $request, OperatorLogin $login): RedirectResponse
    {
        return redirect($login->submit($request, $request->string('email')->toString(), $request->string('password')->toString()), 303);
    }
}
