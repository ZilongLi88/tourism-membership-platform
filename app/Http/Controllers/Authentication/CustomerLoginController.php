<?php

namespace App\Http\Controllers\Authentication;

use App\Http\Requests\CustomerDisambiguationRequest;
use App\Http\Requests\CustomerLoginRequest;
use App\Support\Application\Authentication\CustomerLogin;
use App\Support\Application\Authentication\CustomerLoginFlow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerLoginController
{
    public function create(Request $request, CustomerLoginFlow $flows): Response
    {
        if ($request->query('restart') === '1') {
            $flows->clear($request);
        }

        return Inertia::render('Auth/customer-login', ['register_url' => route('register', [], false), 'continuation' => $flows->current($request)['token'] ?? null]);
    }

    public function store(CustomerLoginRequest $request, CustomerLogin $login): RedirectResponse
    {
        return redirect($login->initial($request, $request->string('name')->toString(),
            $request->string('date_of_birth')->toString(), $request->string('password')->toString()), 303);
    }

    public function disambiguate(CustomerDisambiguationRequest $request, CustomerLogin $login): RedirectResponse
    {
        return redirect($login->continue($request, $request->input('phone'), $request->string('password')->toString()), 303);
    }
}
