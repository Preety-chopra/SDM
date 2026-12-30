<?php

namespace App\Services;

final class SsoReturnUrlService
{
    public function validated(mixed $url): ?string
    {
        $launchUrl = config('sso.launch_url');
        if (! is_string($url) || strlen($url) > 2048
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! is_string($launchUrl) || ! filter_var($launchUrl, FILTER_VALIDATE_URL)) {
            return null;
        }

        $target = parse_url($url);
        $ops = parse_url($launchUrl);
        $scheme = strtolower($target['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true)
            || $scheme !== strtolower($ops['scheme'] ?? '')
            || strtolower($target['host'] ?? '') !== strtolower($ops['host'] ?? '')
            || ($target['port'] ?? ($scheme === 'https' ? 443 : 80)) !== ($ops['port'] ?? ($scheme === 'https' ? 443 : 80))
            || isset($target['user']) || isset($target['pass'])
            || ($target['path'] ?? '/') === ($ops['path'] ?? '/')) {
            return null;
        }

        return $url;
    }
}
