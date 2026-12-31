<?php

declare(strict_types=1);

namespace OpsRegisters\SdmSso;

// Core PHP endpoint: deploy as /sso/sdm-sso.php in OPS Registers.
// The OPS developer must configure the paths and map the session fields below.
ini_set('display_errors', '0');

$bootstrapPath = getenv('OPS_SSO_BOOTSTRAP_PATH') ?: '';

function responseHeaders(): void
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
}

function audit(string $event, array $context = []): void
{
    // Connect this to OPS's existing durable audit logger if it has one.
    // Never pass tokens, state, session IDs, passwords, or keys in $context.
    error_log(json_encode([
        'event' => $event,
        'at' => gmdate('c'),
        'context' => $context,
    ], JSON_UNESCAPED_SLASHES));
}

function stop(int $status, string $reason, string $message): never
{
    audit('ops.sdm_sso.failed', ['reason' => $reason]);
    responseHeaders();
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function base64url(#[\SensitiveParameter] string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        stop(405, 'invalid_method', 'Use the Open SDM link in OPS Registers.');
    }

    // Load the existing OPS bootstrap, session settings and database connection.
    // This file must contain initialization/authentication logic without HTML output.
    if ($bootstrapPath === '' || ! is_file($bootstrapPath) || ! is_readable($bootstrapPath)) {
        stop(503, 'missing_ops_bootstrap', 'SDM sign-in is not configured.');
    }
    require_once $bootstrapPath;

    $sdmBaseUrl = rtrim(getenv('SDM_BASE_URL') ?: 'https://192.168.0.108:5252', '/');
    $privateKeyPath = getenv('SDM_SSO_PRIVATE_KEY_PATH') ?: '';
    $keyPassphrase = getenv('SDM_SSO_KEY_PASSPHRASE') ?: '';
    if (! filter_var($sdmBaseUrl, FILTER_VALIDATE_URL)
        || parse_url($sdmBaseUrl, PHP_URL_SCHEME) !== 'https'
        || parse_url($sdmBaseUrl, PHP_URL_USER) !== null
        || parse_url($sdmBaseUrl, PHP_URL_QUERY) !== null
        || parse_url($sdmBaseUrl, PHP_URL_FRAGMENT) !== null) {
        stop(503, 'invalid_sdm_url', 'SDM sign-in is not configured.');
    }

    if (session_status() !== PHP_SESSION_ACTIVE && ! session_start()) {
        stop(503, 'session_unavailable', 'OPS sign-in is unavailable.');
    }

    // ===== OPS INTEGRATION: map these four values to your REAL login system. =====
    // The bootstrap/auth layer must refresh account status and station/access rights.
    // These values must come from the server-side session/database, never GET/POST.
    $authenticated = ($_SESSION['logged_in'] ?? false) === true;
    $accountEnabled = ($_SESSION['is_enabled'] ?? false) === true;
    $userId = $_SESSION['user_id'] ?? null;
    $stationCode = $_SESSION['station_code'] ?? null;
    // userid must map to an SDM username or employee number, not an unrelated OPS PK.
    // ===== END OPS INTEGRATION =====

    // Policy: every authenticated, enabled OPS user may launch SDM.
    // SDM independently checks its local account, station and feature permissions.
    $canAccessSdm = $authenticated && $accountEnabled;

    if (! $authenticated) {
        stop(401, 'not_authenticated', 'Sign in to OPS Registers, then select Open SDM again.');
    }
    if (! $canAccessSdm) {
        stop(403, 'access_denied', 'Your OPS account cannot launch SDM.');
    }
    if ((! is_string($userId) && ! is_int($userId)) || trim((string) $userId) === ''
        || strlen((string) $userId) > 255 || ! is_string($stationCode)
        || trim($stationCode) === '' || strlen($stationCode) > 50) {
        stop(403, 'identity_unavailable', 'Your user ID or authorized station is unavailable.');
    }
    $userId = (string) $userId;
    session_write_close();

    if (! array_key_exists('state', $_GET)) {
        responseHeaders();
        header('Location: '.$sdmBaseUrl.'/sso/start', true, 302);
        exit;
    }
    $state = $_GET['state'];
    if (! is_string($state) || ! preg_match('/^[a-f0-9]{64}$/D', $state)) {
        stop(400, 'invalid_state', 'Invalid SSO state. Start again from Open SDM.');
    }

    if (! extension_loaded('openssl')) {
        stop(503, 'openssl_unavailable', 'SDM sign-in is unavailable.');
    }
    $keyFile = realpath($privateKeyPath);
    $webRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
    if ($keyFile === false || ! is_file($keyFile) || ! is_readable($keyFile) || $webRoot === false) {
        stop(503, 'private_key_unavailable', 'SDM sign-in is unavailable.');
    }
    $normalizedKey = strtolower(str_replace('\\', '/', $keyFile));
    $normalizedRoot = rtrim(strtolower(str_replace('\\', '/', $webRoot)), '/').'/';
    if (str_starts_with($normalizedKey, $normalizedRoot)) {
        stop(503, 'private_key_in_web_root', 'SDM sign-in is not configured securely.');
    }
    $privateKey = openssl_pkey_get_private(file_get_contents($keyFile), $keyPassphrase);
    if ($privateKey === false || openssl_pkey_get_details($privateKey)['type'] !== OPENSSL_KEYTYPE_RSA) {
        stop(503, 'invalid_private_key', 'SDM sign-in is unavailable.');
    }

    $now = time();
    $expiry = $now + 300;
    $header = ['typ' => 'JWT', 'alg' => 'RS256'];
    $payload = [
        'userid' => $userId,
        'station' => $stationCode,
        'time' => $expiry,
        'iat' => $now,
        'exp' => $expiry,
        'jti' => bin2hex(random_bytes(16)),
        'iss' => 'ops-registers',
        'aud' => 'sdm',
        'state' => $state,
    ];
    $input = base64url(json_encode($header, JSON_THROW_ON_ERROR)).'.'.base64url(json_encode($payload, JSON_THROW_ON_ERROR));
    if (! openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        stop(503, 'signing_failed', 'SDM sign-in is unavailable.');
    }
    $token = $input.'.'.base64url($signature);
    audit('ops.sdm_sso.issued', ['user_id' => $userId, 'station' => $stationCode]);
    responseHeaders();
    header('Location: '.$sdmBaseUrl.'/sso-login?'.http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986), true, 302);
    exit;
} catch (\Throwable) {
    stop(503, 'internal_error', 'SDM sign-in is unavailable. Contact the OPS administrator.');
}
