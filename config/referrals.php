<?php

// Set only through an explicitly approved deployment; no live activation is assumed.
return [
    'enabled' => env('REFERRAL_REWARDS_ENABLED'),
    'activation_date' => env('REFERRAL_REWARDS_ACTIVATION_DATE'),
    'approval_reference' => env('REFERRAL_REWARDS_APPROVAL_REFERENCE'),
];
