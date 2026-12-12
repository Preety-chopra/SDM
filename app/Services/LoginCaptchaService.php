<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use JsonException;
use RuntimeException;

final class LoginCaptchaService
{
    public const SESSION_KEY = 'auth.captcha';

    private const DIGITS = '23456789';

    private const LOWERCASE = 'abcdefghijkmnpqrstuvwxyz';

    private const UPPERCASE = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(private Session $session, private AuditService $audit) {}

    public function image(): string
    {
        $this->session->forget(self::SESSION_KEY);

        $font = config('captcha.font');
        if (! extension_loaded('gd') || ! function_exists('imagettftext') || ! is_readable($font)) {
            throw new RuntimeException('CAPTCHA rendering requires GD with FreeType and the bundled DejaVu font.');
        }

        $code = $this->generateCode();
        $image = $this->render($code, $font);
        $this->session->put(self::SESSION_KEY, Crypt::encryptString(json_encode([
            'code' => $code,
            'expires_at' => now()->getTimestamp() + config('captcha.lifetime'),
        ], JSON_THROW_ON_ERROR)));

        return $image;
    }

    public function verify(#[\SensitiveParameter] mixed $answer): bool
    {
        // Consume before any checks, including a missing answer or corrupt payload.
        $encrypted = $this->session->pull(self::SESSION_KEY);

        if (is_string($encrypted) && is_string($answer) && strlen($answer) === 6) {
            try {
                $payload = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);

                if (is_array($payload)
                    && is_string($payload['code'] ?? null)
                    && is_int($payload['expires_at'] ?? null)
                    && $payload['expires_at'] > now()->getTimestamp()
                    && hash_equals($payload['code'], $answer)) {
                    return true;
                }
            } catch (DecryptException|JsonException) {
                // Reject without reporting plaintext answers or encrypted session data.
            }
        }

        $this->audit->record(null, null, 'auth.captcha_failed');

        return false;
    }

    private function generateCode(): string
    {
        $alphabet = self::DIGITS.self::LOWERCASE.self::UPPERCASE;
        $characters = [];
        foreach ([self::DIGITS, self::LOWERCASE, self::UPPERCASE, $alphabet, $alphabet, $alphabet] as $pool) {
            $characters[] = $pool[random_int(0, strlen($pool) - 1)];
        }

        for ($index = count($characters) - 1; $index > 0; $index--) {
            $other = random_int(0, $index);
            [$characters[$index], $characters[$other]] = [$characters[$other], $characters[$index]];
        }

        return implode('', $characters);
    }

    private function render(#[\SensitiveParameter] string $code, string $font): string
    {
        $image = imagecreatetruecolor(240, 80);
        if ($image === false) {
            throw new RuntimeException('Unable to create the CAPTCHA image.');
        }

        imageantialias($image, true);
        imagefill($image, 0, 0, imagecolorallocate($image, random_int(237, 250), random_int(240, 252), random_int(237, 250)));

        for ($index = 0; $index < 600; $index++) {
            imagesetpixel($image, random_int(0, 239), random_int(0, 79), imagecolorallocate($image, random_int(120, 215), random_int(130, 215), random_int(130, 215)));
        }

        for ($index = 0; $index < 6; $index++) {
            imageline($image, random_int(0, 239), random_int(0, 79), random_int(0, 239), random_int(0, 79), imagecolorallocate($image, random_int(120, 180), random_int(130, 190), random_int(130, 190)));
        }

        for ($index = 0; $index < 3; $index++) {
            imagearc($image, random_int(20, 220), random_int(10, 70), random_int(60, 180), random_int(35, 100), random_int(0, 90), random_int(180, 360), imagecolorallocate($image, random_int(110, 170), random_int(120, 180), random_int(120, 180)));
        }

        $x = 12;
        foreach (str_split($code) as $character) {
            imagettftext($image, random_int(24, 28), random_int(-15, 15), $x, random_int(54, 62), imagecolorallocate($image, random_int(25, 65), random_int(35, 85), random_int(40, 90)), $font, $character);
            $x += random_int(34, 37);
        }

        ob_start();
        try {
            if (! imagepng($image)) {
                throw new RuntimeException('Unable to encode the CAPTCHA image.');
            }

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
