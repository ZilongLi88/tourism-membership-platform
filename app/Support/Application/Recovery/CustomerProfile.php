<?php

namespace App\Support\Application\Recovery;

use App\Http\Requests\CustomerProfileRequest;
use App\Services\CustomerService;
use App\Support\Application\OperationKeys;
use App\Support\Application\PrincipalResolver;
use App\Support\Authentication\PhoneNumber;
use App\Support\Services\JsonObject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class CustomerProfile
{
    public function __construct(private CustomerService $customers, private PrincipalResolver $principals,
        private OperationKeys $keys, private RecoveryFlow $proofs, private RecoveryLimiter $limiter, private FakeRecoverySms $sms) {}

    /** @return array<string, mixed> */
    public function page(Request $request): array
    {
        $principal = $this->principals->require($request);
        $customer = DB::table('customers')->where('id', $principal->ownerId)->firstOrFail();

        return ['profile' => ['name' => $customer->display_name, 'date_of_birth' => $customer->date_of_birth,
            'phone' => $customer->phone, 'phone_verified' => $customer->phone_verified_at !== null,
            'email' => $customer->email, 'home_address' => $customer->home_address],
            'operation_key' => $this->keys->issue($request, 'customer.profile', $principal->ownerId),
            'verification' => $this->proofs->page($request, true)];
    }

    public function update(CustomerProfileRequest $request): void
    {
        $principal = $this->principals->require($request);
        $this->limiter->attempt($request, 'confirm', $principal->accountId."\0".$request->ip());
        $changes = $request->payload(['name', 'phone', 'date_of_birth', 'email', 'home_address']);
        if (isset($changes['phone'])) {
            $stored = DB::table('customers')->where('id', $principal->ownerId)->value('phone');
            try {
                $changedPhone = PhoneNumber::parse($changes['phone'])->e164 !== $stored;
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['phone' => 'Please check the phone number.']);
            }
            if ($changedPhone) {
                $this->sms->available();
            }
        }
        try {
            $receipt = $this->customers->updateProfile($request->operationContext('customer.profile', $principal->ownerId, 'a4-profile-v1', new JsonObject((object) [])),
                $principal->ownerId, $changes, $request->input('current_password'));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['_form' => 'Please check the profile fields.']);
        }
        if ($receipt->identity_change) {
            $request->session()->forget(['phone_flow', 'recovery_flow', 'customer_login_flow']);
            // Carry only this already-validated own-profile intent across our own session rotation.
            // Other A0 keys retain their original session binding. S0 still checks the payload.
            $path = 'application.operation_intents.'.$request->string('operation_key');
            $binding = $request->session()->get($path);
            $request->session()->regenerate();
            $binding['session'] = $request->session()->getId();
            $request->session()->put($path, $binding);
        }
    }
}
