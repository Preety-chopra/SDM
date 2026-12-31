# Configuration loading

The `.env.example` files are documentation, not auto-loaded files. OPS core PHP must
use its existing configuration loader or actual PHP web-server process variables.
The endpoint reads `OPS_SSO_BOOTSTRAP_PATH` first, then loads that file and reads the
other three values. Setting values in a developer's terminal alone does not configure
an already-running Apache/IIS/PHP-FPM process.

If the developer prefers direct non-secret path/URL assignments, replace the relevant
assignments in `public/sdm-sso.php` with the actual deployment values. For example:

```php
// Before the OPS bootstrap is required:
$bootstrapPath = '/var/www/ops/includes/bootstrap.php';

// After the OPS bootstrap is required:
$sdmBaseUrl = 'https://192.168.0.108:5252';
$privateKeyPath = '/var/ops-secrets/private_key.pem';
$keyPassphrase = getenv('SDM_SSO_KEY_PASSPHRASE') ?: '';
```

For a Windows OPS server, corresponding paths could be `C:/OPS/includes/bootstrap.php`
and `C:/ops-secrets/private_key.pem`; choose the real paths on that server. Keep the
private key outside its web root and give read access to the PHP service account.
Do not hardcode the key contents or a secret passphrase in shared source code.

The bootstrap must apply OPS's existing session name/settings and current account
checks. It must not include rendered menus/pages or send output before the redirect.
If account flags are not actual booleans, normalize the trusted database values in
the marked adapter section. An account status of `1` could be mapped with
`$accountEnabled = (int) $opsAccount['is_enabled'] === 1;`, using the real record.

The SDM `.env.example` is a merge checklist. Its application URL, the OPS homepage
link, and OPS `SDM_BASE_URL` must identify the same SDM hostname/IP and port. Clear
SDM's configuration cache after the cutover URL changes.
