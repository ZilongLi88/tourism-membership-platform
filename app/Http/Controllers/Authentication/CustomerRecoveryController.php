<?php

namespace App\Http\Controllers\Authentication;

use App\Http\Requests\CustomerRecoveryRequest;
use App\Support\Application\Admin\ReviewGate;
use App\Support\Application\Recovery\RecoveryFlow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerRecoveryController
{
    public function create(Request $request, RecoveryFlow $flow): Response
    {
        return Inertia::render('Auth/recovery', [...$flow->page($request), 'assisted_available' => app(ReviewGate::class)->enabled()]);
    }

    public function identity(CustomerRecoveryRequest $request, RecoveryFlow $flow): RedirectResponse
    {
        $flow->start($request, $request->identityName(), $request->string('date_of_birth')->toString());

        return redirect('/recovery', 303);
    }

    public function disambiguate(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:64']]);
        $flow->disambiguate($request, $request->string('phone')->toString());

        return redirect('/recovery', 303);
    }

    public function help(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $flow->help($request);

        return redirect('/recovery', 303);
    }

    public function restart(Request $request): RedirectResponse
    {
        $request->session()->forget('recovery_flow');

        return redirect('/recovery', 303);
    }

    public function send(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $flow->send($request);

        return redirect('/recovery', 303)->with('application_status', 'completed');
    }

    public function verify(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{8}\z/D']]);
        $flow->verify($request, $request->string('code')->toString());

        return redirect('/recovery', 303);
    }

    public function reset(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'confirmed', Password::defaults()]]);
        if (Hash::isHashed($request->string('password')->toString())) {
            throw ValidationException::withMessages(['password' => 'Please enter a new password.']);
        }
        $flow->reset($request, $request->string('password')->toString());

        return redirect('/login', 303)->with('application_status', 'completed');
    }
}
