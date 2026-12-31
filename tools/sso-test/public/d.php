<?php

declare(strict_types=1);

// Local OPS Registers simulator. Never deploy this hardcoded identity signer.
ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

function fail(string $message, int $status = 500): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) {
    fail('Run this test page in a browser on the computer hosting it.', 403);
}

$sdmUrl = rtrim(getenv('SSO_TEST_SDM_URL') ?: 'http://192.168.0.108:5252', '/');
if (! filter_var($sdmUrl, FILTER_VALIDATE_URL)
    || ! in_array(parse_url($sdmUrl, PHP_URL_SCHEME), ['http', 'https'], true)
    || parse_url($sdmUrl, PHP_URL_USER) !== null
    || parse_url($sdmUrl, PHP_URL_QUERY) !== null
    || parse_url($sdmUrl, PHP_URL_FRAGMENT) !== null) {
    fail('Set SSO_TEST_SDM_URL to the SDM application URL.');
}

// The initial visit starts a browser-bound flow at SDM; the second visit signs its state.
if (! array_key_exists('state', $_GET)) {
    header('Location: '.$sdmUrl.'/sso/start', true, 302);
    exit;
}

$state = $_GET['state'];
if (! is_string($state) || ! preg_match('/^[a-f0-9]{64}$/D', $state)) {
    fail('Invalid SSO state. Open this page again without query parameters.', 400);
}

if (! extension_loaded('openssl')) {
    fail('Enable the PHP OpenSSL extension.');
}

// Keep the key outside public/. Override with an absolute path if needed.
$privateFile = getenv('SSO_TEST_PRIVATE_KEY') ?: dirname(__DIR__).'/keys/private_key.pem';
$resolvedKey = realpath($privateFile);
$documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
if ($resolvedKey === false || ! is_readable($resolvedKey)) {
    fail('Private key not found. Set SSO_TEST_PRIVATE_KEY to a readable key outside the web root.');
}

$keyPath = str_replace('\\', '/', $resolvedKey);
$rootPath = $documentRoot === false ? '' : rtrim(str_replace('\\', '/', $documentRoot), '/').'/';
if ($rootPath !== '' && str_starts_with(strtolower($keyPath), strtolower($rootPath))) {
    fail('Move the private key outside the web root before testing.');
}

try {
    $privateKey = openssl_pkey_get_private(
        file_get_contents($resolvedKey),
        getenv('SSO_TEST_KEY_PASSPHRASE') ?: '',
    );
    if ($privateKey === false || openssl_pkey_get_details($privateKey)['type'] !== OPENSSL_KEYTYPE_RSA) {
        fail('Cannot load an RSA private key. Check the key and its passphrase.');
    }

    $now = time();
    $expiry = $now + 300;
    $header = ['typ' => 'JWT', 'alg' => 'RS256'];
    $payload = [
        'userid' => getenv('SSO_TEST_USERID') ?: 'sm02',
        'station' => getenv('SSO_TEST_STATION') ?: 'NBAA',
        'time' => $expiry, // Unix expiry in seconds, not the issue time.
        'iat' => $now,
        'exp' => $expiry,
        'jti' => bin2hex(random_bytes(16)),
        'iss' => getenv('SSO_TEST_ISSUER') ?: 'ops-registers',
        'aud' => getenv('SSO_TEST_AUDIENCE') ?: 'sdm',
        'state' => $state,
    ];
    $input = base64url(json_encode($header, JSON_THROW_ON_ERROR)).'.'.base64url(json_encode($payload, JSON_THROW_ON_ERROR));
    if (! openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        fail('Token signing failed.');
    }

    $token = $input.'.'.base64url($signature);
    header('Location: '.$sdmUrl.'/sso-login?'.http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986), true, 302);
    exit;
} catch (Throwable) {
    fail('SSO test failed. Check PHP OpenSSL and the test configuration.');
}
