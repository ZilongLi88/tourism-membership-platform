<?php

namespace App\Support\Application\Registration;

use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Consumes A6 authority; no public handoff issuer or Admin review workflow. */
final class EnrollmentIdentity
{
    public function newIdentity(RegistrationData $data): RegistrationIdentity
    {
        $this->assertNoConflict($data);

        return new RegistrationIdentity((string) Str::uuid(), $data, 'a3-self-registration-eligibility-v1',
            CarbonImmutable::now()->addSeconds((int) config('registration.intent_seconds')));
    }

    public function assertNoConflict(RegistrationData $data): void
    {
        // Exact Name+DOB is lookup evidence, not globally unique. An existing exact
        // candidate needs review; phone alone and fuzzy similarity are never a match.
        if (DB::table('customers')->whereRaw('(normalize(btrim(display_name), NFC) COLLATE "C") = ? COLLATE "C"', [$data->name])
            ->where(fn ($query) => $query->where('date_of_birth', $data->dateOfBirth)
                ->orWhere(fn ($legacy) => $legacy->whereNull('date_of_birth')->where('phone', $data->phone)))->exists()) {
            throw new ApplicationError('registration_requires_review');
        }
    }

    public function guest(#[\SensitiveParameter] string $handoff, RegistrationData $data): RegistrationIdentity
    {
        try {
            $payload = json_decode(Crypt::decryptString($handoff), true);
        } catch (DecryptException) {
            throw new ApplicationError('invalid_guest_approval');
        }
        if (! is_array($payload) || ($payload['purpose'] ?? null) !== 'guest-enrollment-v1'
            || ! is_string($payload['approval'] ?? null) || ! Str::isUuid($payload['approval'])) {
            throw new ApplicationError('invalid_guest_approval');
        }
        $row = DB::table('audit_logs')->where('id', $payload['approval'])->where('action', 'guest-registration.approved.v2')
            ->where('entity_type', 'Customer')->where('actor_kind', 'Operator')->first();
        if ($row === null) {
            throw new ApplicationError('invalid_guest_approval');
        }
        $result = json_decode($row->after_values, true, 512, JSON_THROW_ON_ERROR)['result'];
        $identity = new RegistrationIdentity($result['intent_id'], $data, $result['evidence_reference'],
            CarbonImmutable::parse($result['expires_at']), $result['customer_id'], $result['approval_id'], $result['referral_id']);
        if ($identity->expiresAt->isPast() || $identity->json()->json !== (new JsonObject(json_decode($row->after_values)->result))->json
            || $row->entity_id !== $identity->customerId
            || DB::table('auth_accounts')->where('customer_id', $identity->customerId)->exists()) {
            throw new ApplicationError('invalid_guest_approval');
        }

        return $identity;
    }
}
