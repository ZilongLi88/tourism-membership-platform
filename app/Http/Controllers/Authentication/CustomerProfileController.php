<?php

namespace App\Http\Controllers\Authentication;

use App\Http\Requests\CustomerProfileRequest;
use App\Support\Application\Recovery\CustomerProfile;
use App\Support\Application\Recovery\RecoveryFlow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerProfileController
{
    public function show(Request $request, CustomerProfile $profile): Response
    {
        return Inertia::render('Member/profile', $profile->page($request));
    }

    public function update(CustomerProfileRequest $request, CustomerProfile $profile): RedirectResponse
    {
        $profile->update($request);

        return redirect('/member/profile', 303)->with('application_status', 'completed');
    }

    public function send(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $flow->send($request, true);

        return redirect('/member/profile', 303)->with('application_status', 'completed');
    }

    public function verify(Request $request, RecoveryFlow $flow): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{8}\z/D']]);
        $flow->verify($request, $request->string('code')->toString(), true);

        return redirect('/member/profile', 303)->with('application_status', 'completed');
    }
}
