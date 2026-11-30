<?php

namespace App\Support\Application\Authentication;

use App\Models\AuthAccount;
use App\Models\Customer;
use App\Support\Application\IntendedDestination;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Authentication\AccountCredentials;
use App\Support\Authentication\IdentityLookup;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class CustomerLogin
{
    public function __construct(private IdentityLookup $lookup, private AccountCredentials $credentials,
        private CustomerLoginFlow $flows, private CustomerLoginLimiter $limiter,
        private PrincipalResolver $principals, private IntendedDestination $destinations) {}

    public function initial(Request $request, string $name, string $dob, #[\SensitiveParameter] string $password): string
    {
        // Replace prior query authority even when the next attempt fails.
        $this->flows->clear($request);
        try {
            return $this->authenticate($request, $name, $dob, null, $password);
        } catch (InvalidCustomerLogin $error) {
            // Identical continuation for ALL unsuccessful credentials, not an ambiguity oracle.
            $this->flows->issue($request, $name, $dob);
            throw $error;
        }
    }

    public function continue(Request $request, ?string $phone, #[\SensitiveParameter] string $password): string
    {
        $query = $this->flows->consumeAttempt($request);

        return $this->authenticate($request, $query['name'], $query['dob'], $phone, $password);
    }

    private function authenticate(Request $request, string $name, string $dob, ?string $phone, #[\SensitiveParameter] string $password): string
    {
        $selection = $this->lookup->customer($name, $dob, $phone);
        // For unresolved identities the existing primitive performs only dummy-hash work.
        if (! $this->credentials->verify($selection, $password) || $selection->account === null) {
            throw new InvalidCustomerLogin;
        }
        $account = $this->current($selection->account, $name, $dob, $phone);
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard) {
            throw new LogicException('Customer login requires the web session guard.');
        }
        try {
            $guard->login($account, false);
            $principal = $this->principals->require($request);
            if ($principal->type !== PrincipalType::Customer || $principal->accountId !== $account->getKey()) {
                throw new InvalidCustomerLogin;
            }
            $this->current($account, $name, $dob, $phone);
            $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($account->getAuthPassword()));
            $intended = $request->session()->pull('url.intended');
            $destination = is_string($intended)
                ? $this->destinations->accept(explode('?', $intended, 2)[0], $principal, ['member.home']) : null;
            $this->limiter->succeeded($request);
            $this->flows->clear($request);

            return $destination ?? '/member'; // Phase B owns the protected home.
        } catch (Throwable $error) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw $error instanceof AuthenticationException ? new InvalidCustomerLogin : $error;
        }
    }

    private function current(AuthAccount $verified, string $name, string $dob, ?string $phone): AuthAccount
    {
        // Re-resolve the query without another password check to catch changed/ambiguous evidence.
        $account = $this->lookup->customer($name, $dob, $phone)->account;
        if ($account === null || $account->getKey() !== $verified->getKey() || $account->customer_id === null
            || $account->operator_id !== null || $account->disabled_at !== null
            || $account->getAuthPassword() !== $verified->getAuthPassword()) {
            throw new InvalidCustomerLogin;
        }
        $customer = Customer::query()->find($account->customer_id);
        if ($customer === null || $customer->registered_at === null || $customer->getAttribute('date_of_birth') === null
            || $customer->getAttribute('date_of_birth')->format('Y-m-d') !== $dob || $customer->phone === null || $customer->getAttribute('phone_verified_at') === null
            || IdentityName::normalize($customer->display_name) !== $name) {
            throw new InvalidCustomerLogin;
        }
        try {
            if (PhoneNumber::parse($customer->phone)->e164 !== $customer->phone) {
                throw new InvalidCustomerLogin;
            }
        } catch (InvalidArgumentException) {
            throw new InvalidCustomerLogin;
        }

        // Inactive and VIP/Normal status do not determine basic authentication.
        return $account;
    }
}
