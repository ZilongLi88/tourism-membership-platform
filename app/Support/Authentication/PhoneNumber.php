<?php

namespace App\Support\Authentication;

use InvalidArgumentException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

final readonly class PhoneNumber
{
    private function __construct(public string $e164, public bool $supportsPhaseOneOtp) {}

    public static function parse(string $input): self
    {
        if (strlen($input) > 64 || ! preg_match('/^\+?[0-9 ()\-]+$/D', trim($input))) {
            throw new InvalidArgumentException('Invalid phone number.');
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $phone = $util->parse(trim($input), 'NZ');
        } catch (NumberParseException) {
            throw new InvalidArgumentException('Invalid phone number.');
        }
        if ($phone->hasExtension() || ! $util->isValidNumber($phone)) {
            throw new InvalidArgumentException('Invalid phone number.');
        }

        return new self($util->format($phone, PhoneNumberFormat::E164),
            $phone->getCountryCode() === 64 && $util->getRegionCodeForNumber($phone) === 'NZ'
            && $util->getNumberType($phone) === PhoneNumberType::MOBILE);
    }
}
