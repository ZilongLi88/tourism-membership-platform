<?php

return [
    // Live evidence handling and secure attended transfer are not yet accepted.
    // No environment switch can enable these fixture workflows in production.
    'enabled' => env('ADMIN_REVIEW_ENABLED', false),
    'pair_seconds' => 600,
    'grant_seconds' => 300,
    'request_attempts' => 20,
];
