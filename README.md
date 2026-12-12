<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Login CAPTCHA configuration

Sign-in uses a self-hosted, six-character alphanumeric PNG CAPTCHA alongside the existing password attempt limit.
It requires PHP GD with FreeType, already included in the Sail image. The DejaVu font and its license are bundled in `resources/fonts`.

```dotenv
CAPTCHA_ENABLED=true
```

Keep CAPTCHA enabled in application environments. `phpunit.xml` disables it for existing feature tests; CAPTCHA tests explicitly enable it.
Refresh cached configuration after changing the flag. No external CAPTCHA service, API keys, or Composer package is required.
Run `./vendor/bin/sail artisan migrate` to enable subjectless security audit events.

`GET /captcha/image` creates a fresh challenge and sends a non-cacheable PNG with noise, lines, arcs, varied spacing, and rotated characters.
Ambiguous characters (`0`, `1`, `I`, `O`, `l`, and `o`) are excluded. Codes contain digits, lowercase letters, and uppercase letters.
The code and five-minute expiry are encrypted with Laravel's `Crypt::encryptString()` using the application's AES-256-CBC key and stored only in the server-side session.
Answers are case-sensitive. Every verification attempt consumes the challenge, including missing or incorrect answers and failed password checks.
Refreshing replaces the previous challenge. Login and image requests use session locks to prevent concurrent reuse; use a session/cache driver supporting locks (Sail uses Redis).
Use the Refresh CAPTCHA control to get a new image. CAPTCHA answers are never restored into form input after validation errors.
CAPTCHA rejections are recorded as `auth.captcha_failed` without a user subject, answer, encrypted payload, or submitted credentials.
The audit migration preserves existing records; rollback is refused after subjectless audit events exist.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
