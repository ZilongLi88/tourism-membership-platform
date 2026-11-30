<?php

namespace App\Support\Customers;

use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use InvalidArgumentException;

/** Canonical nonsecret registration intent; credentials are passed separately. */
final readonly class RegistrationData
{
    public string $name;

    public string $phone;

    public string $dateOfBirth;

    public ?string $email;

    public ?string $homeAddress;

    public function __construct(string $name, string $phone, string $dateOfBirth, ?string $email = null, ?string $homeAddress = null)
    {
        $this->name = IdentityName::normalize($name);
        $number = PhoneNumber::parse($phone);
        if (! $number->supportsPhaseOneOtp) {
            throw new InvalidArgumentException('Registration requires a supported NZ mobile destination.');
        }
        $this->phone = $number->e164;
        $this->dateOfBirth = BusinessDate::parse($dateOfBirth)->value;
        $this->email = self::email($email);
        $this->homeAddress = self::address($homeAddress);
    }

    public static function email(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = strtolower(trim($value));
        if (strlen($value) > 255 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid optional email.');
        }

        return $value;
    }

    public static function address(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 1000) {
            throw new InvalidArgumentException('Invalid optional home address.');
        }

        return $value;
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['display_name' => $this->name, 'phone' => $this->phone, 'date_of_birth' => $this->dateOfBirth,
            'email' => $this->email, 'home_address' => $this->homeAddress]);
    }
}
