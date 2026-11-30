<?php

namespace App\Http\Controllers\Authentication;

use App\Support\Application\Admin\AssistedRecovery;
use App\Support\Application\Recovery\RecoveryFlow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AssistedRecoveryController
{
    public function create(Request $request, AssistedRecovery $flow): Response
    {
        return Inertia::render('Auth/assisted-recovery', $flow->page($request));
    }

    public function start(Request $request, AssistedRecovery $flow): RedirectResponse
    {
        $request->validate(['customer_id' => ['prohibited'], 'auth_account_id' => ['prohibited']]);
        $flow->start($request);

        return redirect('/recovery/assisted', 303);
    }

    public function reset(Request $request, AssistedRecovery $assisted, RecoveryFlow $recovery): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'confirmed', Password::defaults()], 'continuation' => ['required', 'string', 'size:64'], 'customer_id' => ['prohibited'], 'auth_account_id' => ['prohibited'], 'grant_id' => ['prohibited']]);
        if (Hash::isHashed($request->string('password')->toString())) {
            throw ValidationException::withMessages(['password' => 'Please enter a new password.']);
        }
        $recovery->resetAssisted($request, $request->string('password')->toString(), $assisted);

        return redirect('/login', 303)->with('application_status', 'completed');
    }
}
