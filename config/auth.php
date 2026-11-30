<?php

use App\Models\AuthAccount;

return [
    'defaults' => ['guard' => 'web', 'passwords' => 'auth_accounts'],
    'guards' => ['web' => ['driver' => 'session', 'provider' => 'auth_accounts']],
    'providers' => [
        'operator_passwords' => ['driver' => 'operator_passwords', 'model' => AuthAccount::class],
        'auth_accounts' => [
            'driver' => 'eloquent',
            'model' => AuthAccount::class,
        ],
    ],
    'passwords' => [
        'auth_accounts' => [
            'provider' => 'operator_passwords',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],
    'password_timeout' => 10800,
];
