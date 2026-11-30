<?php

return [
    // Independent secret used by the approved OTP primitive; never fall back to APP_KEY.
    'key' => env('AUTH_PROOF_KEY'),
    'key_id' => env('AUTH_PROOF_KEY_ID'),
];
