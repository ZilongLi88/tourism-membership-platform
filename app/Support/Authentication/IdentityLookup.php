<?php

namespace App\Support\Authentication;

use App\Models\AuthAccount;
use App\Models\Customer;
use App\Support\Services\BusinessDate;
use InvalidArgumentException;

/** Lookup only; no credential verification, provisioning, session login or entitlement calculation. */
final class IdentityLookup
{
    public function customer(string $name, string $dateOfBirth, ?string $phone = null): IdentityLookupResult
    {
        try {
            $name = IdentityName::normalize($name);
            $date = BusinessDate::parse($dateOfBirth);
        } catch (InvalidArgumentException) {
            return new IdentityLookupResult(null);
        }
        $query = Customer::query()->whereRaw('(normalize(btrim(display_name), NFC) COLLATE "C") = ? COLLATE "C"', [$name])->where('date_of_birth', $date->value);
        $candidates = (clone $query)->limit(2)->get(['id']);
        if ($candidates->count() > 1) {
            if ($phone === null) {
                return new IdentityLookupResult(null, true);
            }
            try {
                $canonical = PhoneNumber::parse($phone)->e164;
            } catch (InvalidArgumentException) {
                return new IdentityLookupResult(null);
            }
            $candidates = $query->where('phone', $canonical)->limit(2)->get(['id']);
        }
        if ($candidates->count() !== 1) {
            return new IdentityLookupResult(null, $candidates->count() > 1);
        }
        $account = AuthAccount::query()->enabled()->where('customer_id', $candidates->first()->getKey())->first();

        return new IdentityLookupResult($account);
    }

    public function operator(string $email): IdentityLookupResult
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return new IdentityLookupResult(null);
        }

        return new IdentityLookupResult(AuthAccount::query()->enabled()->whereNotNull('operator_id')->where('email', $email)->first());
    }
}
