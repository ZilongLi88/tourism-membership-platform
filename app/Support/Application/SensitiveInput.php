<?php

namespace App\Support\Application;

final class SensitiveInput
{
    public const FIELDS = [
        'password', 'password_confirmation', 'current_password', 'password_hash', 'remember_token',
        'otp', 'otp_code', 'code', 'token', 'recovery_token', 'reset_token', 'proof', 'proof_token',
        'pairing_reference', 'handoff', 'continuation', 'claim_token', 'operation_key', 'secret', 'api_key', 'authorization', 'credentials',
    ];

    /** Error responses never flash submitted values, including unknown future secret names. */
    public static function fieldName(string $name): string
    {
        return preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.]{0,100}\z/D', $name) === 1 ? $name : '_form';
    }
}
