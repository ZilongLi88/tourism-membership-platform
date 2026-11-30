<?php

return [
    // No live adapter exists. Both an explicit enable flag and local/testing are required.
    'enabled' => env('REGISTRATION_ENABLED', false),
    'delivery' => env('REGISTRATION_DELIVERY', 'disabled'),
    // Explicit fictional destinations in canonical E.164 form; never inferred from customer records.
    'local_capture' => [
        'enabled' => env('LOCAL_REGISTRATION_OTP_CAPTURE', false),
        'phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOCAL_REGISTRATION_OTP_PHONES', ''))))),
    ],
    'intent_seconds' => 1800,
    'otp_seconds' => 300,
    'otp_attempts' => 5,
    'resend_seconds' => 60,
    'request_attempts' => 60,
    'request_ip_attempts' => 60,
    'details_attempts' => 5,
    'details_ip_attempts' => 30,
    'send_attempts' => 5,
    'send_ip_attempts' => 30,
    'verify_attempts' => 10,
    'verify_ip_attempts' => 30,
    'complete_attempts' => 5,
    'complete_ip_attempts' => 30,
];
