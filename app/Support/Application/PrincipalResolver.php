<?php

namespace App\Support\Application;

use App\Models\AuthAccount;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;

final class PrincipalResolver
{
    public function resolve(Request $request): ?Principal
    {
        $sessionAccount = $this->sessionGuard()->user();
        if ($sessionAccount === null) {
            return null;
        }

        // Re-read persisted ownership/disablement even when the guard has cached a user.
        $account = $this->persistedAccount($sessionAccount);
        if ($account === null || $account->disabled_at !== null
            || (($account->customer_id === null) === ($account->operator_id === null))) {
            $this->reject($request);
        }

        $customer = $account->customer_id !== null;
        if (! ($customer ? $account->customer()->exists() : $account->operator()->exists())) {
            $this->reject($request);
        }

        return new Principal((string) $account->getKey(),
            $customer ? PrincipalType::Customer : PrincipalType::Operator,
            (string) ($customer ? $account->customer_id : $account->operator_id),
            ! $customer && $account->email_verified_at !== null);
    }

    public function require(Request $request): Principal
    {
        return $this->resolve($request) ?? throw $this->unauthenticated($request);
    }

    public function unauthenticated(Request $request): AuthenticationException
    {
        return new AuthenticationException('Unauthenticated.', ['web'],
            $request->is('admin', 'admin/*') ? '/admin/login' : '/login');
    }

    private function sessionGuard(): SessionGuard
    {
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard) {
            throw new LogicException('HTTP principals require the configured web session guard.');
        }

        return $guard;
    }

    private function persistedAccount(Authenticatable $sessionAccount): ?AuthAccount
    {
        return $sessionAccount instanceof AuthAccount
            ? AuthAccount::query()->find($sessionAccount->getAuthIdentifier()) : null;
    }

    private function reject(Request $request): never
    {
        // Clear this session without attempting a credential write on an invalid owner.
        $this->sessionGuard()->logoutCurrentDevice();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        throw $this->unauthenticated($request);
    }
}
