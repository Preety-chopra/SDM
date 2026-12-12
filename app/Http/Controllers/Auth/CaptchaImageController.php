<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\LoginCaptchaService;
use Illuminate\Http\Response;

class CaptchaImageController extends Controller
{
    public function __invoke(LoginCaptchaService $captcha): Response
    {
        abort_unless(config('captcha.enabled'), 404);

        return response($captcha->image(), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
