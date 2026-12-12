<?php

return [
    'enabled' => env('CAPTCHA_ENABLED', true),
    'lifetime' => 300,
    'font' => resource_path('fonts/DejaVuSans-Bold.ttf'),
];
