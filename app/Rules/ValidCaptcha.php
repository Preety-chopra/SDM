<?php

namespace App\Rules;

use App\Services\LoginCaptchaService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class ValidCaptcha implements ValidationRule
{
    /**
     * Indicates whether the rule should be implicit.
     */
    public bool $implicit = true;

    public function __construct(private LoginCaptchaService $captcha) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->captcha->verify($value)) {
            $fail('The CAPTCHA code is missing, incorrect, or expired. Refresh the image and try again.');
        }
    }
}
