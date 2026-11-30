<?php

return [
    'identifier_attempts' => (int) env('OPERATOR_LOGIN_IDENTIFIER_ATTEMPTS', 5),
    'ip_attempts' => (int) env('OPERATOR_LOGIN_IP_ATTEMPTS', 30),
    'decay_seconds' => (int) env('OPERATOR_LOGIN_DECAY_SECONDS', 60),
];
