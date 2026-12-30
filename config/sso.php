<?php

return [
    'launch_url' => env('SSO_LAUNCH_URL'),
    'issuer' => env('SSO_ISSUER', 'ops-registers'),
    'audience' => env('SSO_AUDIENCE', 'sdm'),
    'public_key_path' => env('SSO_PUBLIC_KEY_PATH', storage_path('app/keys/public_key.pem')),
    'max_lifetime' => (int) env('SSO_MAX_LIFETIME', 300),
    'clock_skew' => (int) env('SSO_CLOCK_SKEW', 30),
];
