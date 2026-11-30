<?php

return [
    'enabled' => env('RECOVERY_ENABLED', false),
    'delivery' => env('RECOVERY_DELIVERY', 'disabled'),
    'intent_seconds' => 1800,
    'continuation_seconds' => 300,
    'otp_seconds' => 300,
    'grant_seconds' => 300,
    'otp_attempts' => 5,
    'resend_seconds' => 60,
    'request_attempts' => 60, 'request_ip_attempts' => 60,
    'identity_attempts' => 5, 'identity_ip_attempts' => 30,
    'send_attempts' => 5, 'send_ip_attempts' => 30,
    'verify_attempts' => 10, 'verify_ip_attempts' => 30,
    'complete_attempts' => 5, 'complete_ip_attempts' => 30,
    'confirm_attempts' => 5, 'confirm_ip_attempts' => 30,
];
