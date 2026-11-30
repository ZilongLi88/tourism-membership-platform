<?php

return [
    'identifier_attempts' => (int) env('CUSTOMER_LOGIN_IDENTIFIER_ATTEMPTS', 5),
    'ip_attempts' => (int) env('CUSTOMER_LOGIN_IP_ATTEMPTS', 30),
    'decay_seconds' => (int) env('CUSTOMER_LOGIN_DECAY_SECONDS', 60),
    'flow_seconds' => (int) env('CUSTOMER_LOGIN_FLOW_SECONDS', 300),
];
