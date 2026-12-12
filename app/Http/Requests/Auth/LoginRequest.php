<?php

namespace App\Http\Requests\Auth;

use App\Enums\UserRole;
use App\Models\Station;
use App\Models\User;
use App\Rules\ValidCaptcha;
use App\Services\AuthenticationService;
use App\Services\LoginCaptchaService;
use App\Services\UserSessionService;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(LoginCaptchaService $captcha): array
    {
        $rules = [
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'station_id' => ['nullable', 'integer', Rule::exists(Station::class, 'id')->where('is_active', true)],
        ];

        if (config('captcha.enabled')) {
            $rules['captcha'] = [new ValidCaptcha($captcha)];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('username')) {
                return;
            }

            $this->ensureIsNotRateLimited();

            if ($validator->errors()->has('captcha')) {
                RateLimiter::hit($this->throttleKey());
            }
        }];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(AuthenticationService $authentication): void
    {
        $this->ensureIsNotRateLimited();

        if (! $authentication->attempt(
            $this->string('username')->toString(),
            $this->string('password')->toString(),
            function (User $user): bool {
                $this->ensureStationIsSelectedWhenRequired($user);

                return true;
            },
        )) {
            $this->failAuthentication();
        }

        $this->session()->put(UserSessionService::LAST_ACTIVITY_KEY, now()->getTimestamp());
        RateLimiter::clear($this->throttleKey());
    }

    private function ensureStationIsSelectedWhenRequired(User $user): void
    {
        if ($this->filled('station_id') || ! $user->hasAnyRole([
            UserRole::Station->value,
            UserRole::StationManager->value,
            'station_controller',
        ])) {
            return;
        }

        throw ValidationException::withMessages([
            'station_id' => 'Select a station to sign in as a Station Controller or Station Manager.',
        ]);
    }

    private function failAuthentication(): never
    {
        RateLimiter::hit($this->throttleKey());
        throw ValidationException::withMessages(['username' => trans('auth.failed')]);
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'username' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('username')).'|'.$this->ip());
    }
}
