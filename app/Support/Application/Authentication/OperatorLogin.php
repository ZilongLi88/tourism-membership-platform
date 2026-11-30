<?php

namespace App\Support\Application\Authentication;

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Support\Application\IntendedDestination;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Authentication\AccountCredentials;
use App\Support\Authentication\IdentityLookup;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\ServiceAccess;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** HTTP session orchestration, never a replayable domain operation. */
final readonly class OperatorLogin
{
    public function __construct(private IdentityLookup $lookup, private AccountCredentials $credentials, private ServiceAccess $access,
        private PrincipalResolver $principals, private IntendedDestination $destinations, private OperatorLoginLimiter $limiter) {}

    public function submit(Request $request, string $email, #[\SensitiveParameter] string $password): string
    {
        $selection = $this->lookup->operator($email);
        if (! $this->credentials->verify($selection, $password) || $selection->account === null) {
            throw new InvalidOperatorLogin;
        }
        $account = AuthAccount::query()->find($selection->account->getKey());
        // Reject changes since verification rather than accepting stale credential evidence.
        if ($account === null || $account->operator_id === null || $account->customer_id !== null
            || $account->disabled_at !== null || $account->email_verified_at === null
            || $account->email !== $email || $account->getAuthPassword() !== $selection->account->getAuthPassword()) {
            throw new InvalidOperatorLogin;
        }
        $this->eligible($account);
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard) {
            throw new LogicException('Operator login requires the web session guard.');
        }
        // Installed Laravel regenerates/destroys the old session and rotates CSRF here.
        try {
            $guard->login($account, false);
            $principal = $this->principals->require($request);
            if ($principal->type !== PrincipalType::Operator || ! $principal->operatorEmailVerified) {
                throw new InvalidOperatorLogin;
            }
            $fresh = AuthAccount::query()->find($account->getKey());
            if ($fresh === null || $fresh->email !== $email || $fresh->getAuthPassword() !== $account->getAuthPassword()) {
                throw new InvalidOperatorLogin;
            }
            $this->eligible($fresh);
            $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($account->getAuthPassword()));
            $intended = $request->session()->pull('url.intended');
            $destination = is_string($intended)
                ? $this->destinations->accept(explode('?', $intended, 2)[0], $principal, ['admin.home']) : null;
            $this->limiter->succeeded($request);

            return $destination ?? '/admin'; // Phase B supplies the protected home; no placeholder route.
        } catch (Throwable $error) {
            // Failed login cleanup only; this is not a public logout workflow.
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw $error instanceof AuthenticationException ? new InvalidOperatorLogin : $error;
        }
    }

    private function eligible(AuthAccount $account): void
    {
        try {
            $this->access->admin(DB::connection(), new ActorContext(AuditActorKind::Operator,
                operatorId: $account->operator_id, initiatingAccountId: $account->getKey()));
        } catch (ApplicationError $error) {
            if ($error->reasonCode !== 'forbidden') {
                throw $error;
            }
            throw new InvalidOperatorLogin;
        }
    }
}
