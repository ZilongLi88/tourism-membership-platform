<?php

namespace App\Http\Controllers\Authentication;

use App\Http\Requests\CustomerRegistrationRequest;
use App\Support\Application\Registration\RegistrationFlow;
use App\Support\Application\Registration\RegistrationPassword;
use App\Support\Application\Registration\RegistrationValidation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerRegistrationController
{
    public function create(Request $request, RegistrationFlow $flow): Response
    {
        return Inertia::render('Auth/register', [...$flow->page($request), 'login_url' => route('login', [], false), 'locale' => RegistrationValidation::locale($request), 'today' => now('Pacific/Auckland')->toDateString(), 'password_requirements' => RegistrationPassword::requirements()]);
    }

    public function store(CustomerRegistrationRequest $request, RegistrationFlow $flow): RedirectResponse
    {
        $flow->start($request, $request->registrationData(), $request->input('handoff'));

        return redirect('/register?locale='.RegistrationValidation::locale($request), 303);
    }

    public function restart(Request $request, RegistrationFlow $flow): RedirectResponse
    {
        $flow->restart($request);

        return redirect('/register?locale='.RegistrationValidation::locale($request), 303);
    }

    public function send(Request $request, RegistrationFlow $flow): RedirectResponse
    {
        $flow->send($request);

        return redirect('/register', 303)->with('status', 'A verification code was requested.');
    }

    public function verify(Request $request, RegistrationFlow $flow): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{8}\z/D']]);
        $flow->verify($request, $request->string('code')->toString());

        return redirect('/register?locale='.RegistrationValidation::locale($request), 303);
    }

    public function complete(Request $request, RegistrationFlow $flow): RedirectResponse
    {
        RegistrationPassword::validate($request);

        return redirect($flow->complete($request, $request->string('password')->toString()), 303);
    }
}
