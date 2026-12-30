<?php

namespace App\Services;

use App\Exceptions\SsoAuthenticationException;
use JsonException;

final class SsoTokenService
{
    /** @return array{userid: string, station: string, time: int, iat: int, jti: string, iss: string, aud: string, state: string} */
    public function verify(#[\SensitiveParameter] string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new SsoAuthenticationException('invalid_token');
        }

        [$header, $payload, $signature] = $parts;
        $headerData = $this->decodeJson($header);
        if (($headerData['alg'] ?? null) !== 'RS256' || ($headerData['typ'] ?? null) !== 'JWT') {
            throw new SsoAuthenticationException('invalid_header');
        }

        $keyPath = config('sso.public_key_path');
        if (! is_string($keyPath) || ! is_readable($keyPath)) {
            throw new SsoAuthenticationException('public_key_unavailable', 503);
        }

        $key = openssl_pkey_get_public(file_get_contents($keyPath));
        if ($key === false || openssl_pkey_get_details($key)['type'] !== OPENSSL_KEYTYPE_RSA) {
            throw new SsoAuthenticationException('public_key_invalid', 503);
        }

        if (openssl_verify($header.'.'.$payload, $this->decode($signature), $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new SsoAuthenticationException('invalid_signature');
        }

        $claims = $this->decodeJson($payload);
        foreach (['userid' => 255, 'station' => 50, 'jti' => 128, 'iss' => 255, 'aud' => 255, 'state' => 64] as $field => $limit) {
            if (! isset($claims[$field]) || ! is_string($claims[$field])
                || trim($claims[$field]) === '' || strlen($claims[$field]) > $limit) {
                throw new SsoAuthenticationException('invalid_claims');
            }
        }

        if (! preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $claims['jti'])
            || ! preg_match('/^[a-f0-9]{64}$/D', $claims['state'])
            || $claims['iss'] !== config('sso.issuer') || $claims['aud'] !== config('sso.audience')) {
            throw new SsoAuthenticationException('invalid_claims');
        }

        $now = now()->getTimestamp();
        if (! isset($claims['time'], $claims['iat']) || ! is_int($claims['time']) || ! is_int($claims['iat'])
            || $claims['time'] <= $now || $claims['iat'] > $now + config('sso.clock_skew')
            || $claims['time'] <= $claims['iat']
            || config('sso.max_lifetime') < $claims['time'] - $claims['iat']
            || (array_key_exists('exp', $claims) && $claims['exp'] !== $claims['time'])) {
            throw new SsoAuthenticationException('invalid_expiry');
        }

        return $claims;
    }

    private function decode(#[\SensitiveParameter] string $segment): string
    {
        if ($segment === '' || ! preg_match('/^[A-Za-z0-9_-]+$/D', $segment) || strlen($segment) % 4 === 1) {
            throw new SsoAuthenticationException('invalid_encoding');
        }

        $decoded = base64_decode(strtr($segment, '-_', '+/').str_repeat('=', (4 - strlen($segment) % 4) % 4), true);
        if ($decoded === false) {
            throw new SsoAuthenticationException('invalid_encoding');
        }

        return $decoded;
    }

    /** @return array<string, mixed> */
    private function decodeJson(#[\SensitiveParameter] string $segment): array
    {
        try {
            $data = json_decode($this->decode($segment), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SsoAuthenticationException('invalid_json');
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new SsoAuthenticationException('invalid_json');
        }

        return $data;
    }
}
