<?php

return [
    // Operational bounds, not delivery permission. S9 Phase A never invokes transport.
    'max_attempts' => (int) env('NOTIFICATION_MAX_ATTEMPTS', 5),
    'lease_seconds' => (int) env('NOTIFICATION_LEASE_SECONDS', 60),
    'batch_size' => (int) env('NOTIFICATION_BATCH_SIZE', 100),
];
