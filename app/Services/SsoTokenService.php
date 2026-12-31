<?php

namespace App\Services;

use App\Exceptions\SsoAuthenticationException;
use JsonException;

final class SsoTokenService
{
    /**
     * @return array{
     *     userid: string,
     *     station: string,
     *     time: int,
     *     exp: int,
     *     iat: int,
     *     jti: string,
     *     iss: string,
     *     aud: string
     * }
     */
    public function verify(#[\SensitiveParameter] string $token): array
    {
        // ------------------------------------------
        // Split JWT
        // ------------------------------------------

        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new SsoAuthenticationException('invalid_token');
        }

        [$header, $payload, $signature] = $parts;


        // ------------------------------------------
        // Validate JWT header
        // ------------------------------------------

        $headerData = $this->decodeJson($header);

        if (
            ($headerData['alg'] ?? null) !== 'RS256' ||
            ($headerData['typ'] ?? null) !== 'JWT'
        ) {
            throw new SsoAuthenticationException('invalid_header');
        }


        // ------------------------------------------
        // Load OPS public RSA key
        // ------------------------------------------

        $keyPath = config('sso.public_key_path');

        if (
            !is_string($keyPath) ||
            !is_readable($keyPath)
        ) {
            throw new SsoAuthenticationException(
                'public_key_unavailable',
                503
            );
        }

        $keyContents = file_get_contents($keyPath);

        if ($keyContents === false) {
            throw new SsoAuthenticationException(
                'public_key_unavailable',
                503
            );
        }

        $key = openssl_pkey_get_public($keyContents);

        if ($key === false) {
            throw new SsoAuthenticationException(
                'public_key_invalid',
                503
            );
        }

        $keyDetails = openssl_pkey_get_details($key);

        if (
            $keyDetails === false ||
            $keyDetails['type'] !== OPENSSL_KEYTYPE_RSA
        ) {
            throw new SsoAuthenticationException(
                'public_key_invalid',
                503
            );
        }


        // ------------------------------------------
        // Verify RS256 signature
        // ------------------------------------------

        $signatureData = $this->decode($signature);

        $verified = openssl_verify(
            $header . '.' . $payload,
            $signatureData,
            $key,
            OPENSSL_ALGO_SHA256
        );

        if ($verified !== 1) {
            throw new SsoAuthenticationException(
                'invalid_signature'
            );
        }


        // ------------------------------------------
        // Decode JWT payload
        // ------------------------------------------

        $claims = $this->decodeJson($payload);


        // ------------------------------------------
        // Validate required string claims
        // STATE REMOVED
        // ------------------------------------------

        $requiredFields = [
            'userid' => 255,
            'station' => 50,
            'jti' => 128,
            'iss' => 255,
            'aud' => 255,
        ];

        foreach ($requiredFields as $field => $limit) {

            if (
                !isset($claims[$field]) ||
                !is_string($claims[$field]) ||
                trim($claims[$field]) === '' ||
                strlen($claims[$field]) > $limit
            ) {
                throw new SsoAuthenticationException(
                    'invalid_claims'
                );
            }
        }


        // ------------------------------------------
        // Validate JWT ID, issuer and audience
        // ------------------------------------------

        if (
            !preg_match(
                '/^[A-Za-z0-9_-]{16,128}$/D',
                $claims['jti']
            ) ||
            $claims['iss'] !== config('sso.issuer') ||
            $claims['aud'] !== config('sso.audience')
        ) {
            throw new SsoAuthenticationException(
                'invalid_claims'
            );
        }


        // ------------------------------------------
        // Validate timestamps
        // ------------------------------------------

        $now = now()->getTimestamp();

        if (
            !isset(
                $claims['time'],
                $claims['iat'],
                $claims['exp']
            ) ||
            !is_int($claims['time']) ||
            !is_int($claims['iat']) ||
            !is_int($claims['exp']) ||
            $claims['time'] <= $now ||
            $claims['iat'] > $now + config('sso.clock_skew') ||
            $claims['time'] <= $claims['iat'] ||
            $claims['exp'] !== $claims['time'] ||
            $claims['time'] - $claims['iat'] >
                config('sso.max_lifetime')
        ) {
            throw new SsoAuthenticationException(
                'invalid_expiry'
            );
        }


        // ------------------------------------------
        // Return verified claims
        // ------------------------------------------

        return $claims;
    }


    // ----------------------------------------------
    // Base64 URL decoding
    // ----------------------------------------------

    private function decode(
        #[\SensitiveParameter] string $segment
    ): string {

        if (
            $segment === '' ||
            !preg_match('/^[A-Za-z0-9_-]+$/D', $segment) ||
            strlen($segment) % 4 === 1
        ) {
            throw new SsoAuthenticationException(
                'invalid_encoding'
            );
        }

        $decoded = base64_decode(
            strtr($segment, '-_', '+/') .
            str_repeat(
                '=',
                (4 - strlen($segment) % 4) % 4
            ),
            true
        );

        if ($decoded === false) {
            throw new SsoAuthenticationException(
                'invalid_encoding'
            );
        }

        return $decoded;
    }


    // ----------------------------------------------
    // JSON decoding
    // ----------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(
        #[\SensitiveParameter] string $segment
    ): array {

        try {

            $data = json_decode(
                $this->decode($segment),
                true,
                32,
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException $exception) {

            throw new SsoAuthenticationException(
                'invalid_json'
            );
        }

        if (
            !is_array($data) ||
            array_is_list($data)
        ) {
            throw new SsoAuthenticationException(
                'invalid_json'
            );
        }

        return $data;
    }
}
