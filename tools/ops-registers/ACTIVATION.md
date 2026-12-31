# OPS Registers -> SDM activation procedure

Start with this document. `README.md` gives the detailed endpoint integration notes.
The supplied endpoint is core PHP 8.3+ with OpenSSL and has no Laravel/Composer dependency.

## 1. Agree on these deployment values

| Item | Current/example value | Who supplies the final value |
| --- | --- | --- |
| SDM public base URL | `https://192.168.0.108:5252` | SDM administrator |
| OPS public origin | `https://YOUR-OPS-HOST` | OPS administrator |
| OPS signing endpoint | `https://YOUR-OPS-HOST/sso/sdm-sso.php` | OPS developer |
| OPS bootstrap/authentication file | Absolute server path | OPS developer |
| Private signing key | Existing RSA private key, outside web root | Authorized administrator |
| Signed user identifier | SDM username or employee number | Both application owners |
| Station | Current authorized OPS station mapped to SDM `stations.code` | Both application owners |

Replace every `YOUR-OPS-HOST` and example filesystem path before deployment. The
LAN SDM address works only for users able to reach that network. For a final SDM
hostname, use the same base URL in SDM `APP_URL`, OPS `SDM_BASE_URL`, and all links.

## 2. Deploy the endpoint on the OPS server

Copy `public/sdm-sso.php` to the OPS web root's `sso/sdm-sso.php` path. Use the
existing OPS HTTPS web server and PHP runtime. Only the PHP endpoint and the chosen
homepage-link snippet belong in web-served application locations; configuration,
documentation, and key reference files do not need to be published.

Install the existing private key outside the web root, readable by the OPS PHP
service account. The package does not contain that key. If the same tested key pair
is retained, SDM's existing public key can remain in place.

## 3. Configure the core PHP endpoint

Use `configuration/ops-server.env.example` as the list of settings. A core PHP
application does not automatically load `.env` files. Choose either:

- Set actual environment variables for the PHP web-server process, or
- Replace the endpoint's corresponding configuration assignments with values from
  OPS's existing server-owned configuration. `configuration/README.md` gives examples.

`OPS_SSO_BOOTSTRAP_PATH` must be available before the endpoint can load OPS. Its
bootstrap must initialize the correct OPS session/authentication without producing
HTML/debug output. It should refresh enabled status and station authorization from
the existing OPS account records. Restart/reload the OPS PHP service if its process
environment was changed.

## 4. Adapt the marked authentication section

The endpoint's marked section currently reads example session keys:

```php
$authenticated = ($_SESSION['logged_in'] ?? false) === true;
$accountEnabled = ($_SESSION['is_enabled'] ?? false) === true;
$userId = $_SESSION['user_id'] ?? null;
$stationCode = $_SESSION['station_code'] ?? null;
```

Map these four values to the real OPS login/session/database implementation. The
boolean comparisons are intentional: if OPS stores `1` or `'Y'`, convert that trusted
database value to a boolean in the adapter. Do not hardcode successful login/enabled
values. Never obtain the user identifier or station authorization from GET/POST.

The chosen policy is **all authenticated, enabled OPS users may launch SDM**:

```php
$canAccessSdm = $authenticated && $accountEnabled;
```

No separate OPS access flag, per-user launch list, role claim, or SDM database
connection is required in OPS. If OPS's internal numeric user ID is unrelated to
SDM's username/employee number, map it to the shared identifier here.

## 5. Prepare the corresponding SDM accounts

In SDM, create or verify every intended user's matching username/employee number,
enabled status, and assigned SDM role/permissions. Verify station-code mappings and
active station records. SSO does not create accounts or copy roles from OPS.

SDM rejects missing/disabled local accounts during SSO. It checks action permissions
after authentication, such as `sdm_memos.create` for memo creation. There is currently
no additional global "access SDM" permission required at the SSO entry point.

## 6. Add the OPS link

`examples/homepage-link.html` is the basic link. Add it to the existing logged-in OPS
homepage. To return to the precise register page on SDM logout, use the PHP example
in `examples/homepage-link-with-return.php.txt` and configure the fixed trusted OPS
origin. Include ordinary register/home pages, not the signing endpoint, as the
return destination. SDM permits only return URLs matching its configured OPS origin.

## 7. Activate the real OPS endpoint in SDM

Update existing entries in SDM's `.env` using `configuration/sdm.env.example`.
The key cutover setting is:

```dotenv
SSO_LAUNCH_URL=https://YOUR-OPS-HOST/sso/sdm-sso.php
```

Retain SDM's existing application key, database/Redis settings and secure cookies.
In the current Windows checkout on Computer A:

```powershell
Set-Location C:\Project\sdm
docker compose exec -T laravel.test php artisan config:clear
docker compose exec -T laravel.test php artisan route:list --path=sso
```

On a Sail-capable environment the equivalent cache command is
`./vendor/bin/sail artisan config:clear`. Do not replace the whole `.env` with the
example. Preserve the earlier simulator launch URL if a test rollback is needed.

## 8. Verify the complete browser flow

```text
Logged-in OPS user selects Open SDM
  -> SDM /sso/start creates browser-bound state
  -> OPS /sso/sdm-sso.php authenticates the OPS user and signs a fresh token
  -> SDM /sso-login verifies and consumes the token
  -> SDM dashboard or Station Controller memo-creation page
```

Use one browser throughout. An expired OPS login receives 401 from the supplied
endpoint: sign in to OPS and click Open SDM again. Keep both servers' clocks
synchronized; the token lasts 300 seconds and SDM's default future issue-time
tolerance is 30 seconds. Do not relax validation to compensate for incorrect clocks.

Run the checks in `TESTING-AND-TROUBLESHOOTING.md`, including actual OPS authentication
and live station/access rules. The package's automated tests use an OPS fixture;
they cannot validate the real OPS application's authentication adapter.

## 9. Retire the client-side simulator

After the real flow is accepted, stop Computer B's `d.php` server and disable any
simulator startup task. Normal user computers need a browser, network access, and
trust in the HTTPS certificates. They do not need PHP or the private signing key.

## Files in this package

| File | Purpose |
| --- | --- |
| `public/sdm-sso.php` | Core PHP OPS signing endpoint |
| `README.md` | Detailed developer integration notes |
| `ACTIVATION.md` | Deployment/cutover procedure |
| `TOKEN-CONTRACT.md` | Exact header, fields and SDM validation contract |
| `TESTING-AND-TROUBLESHOOTING.md` | Acceptance checks and failure reasons |
| `configuration/ops-server.env.example` | OPS process configuration names/examples |
| `configuration/sdm.env.example` | SDM settings to merge at cutover |
| `configuration/README.md` | Configuration loading and path guidance |
| `examples/homepage-link.html` | Basic homepage link |
| `examples/homepage-link-with-return.php.txt` | PHP snippet preserving the OPS return page |
| `reference/sdm-public-key.pem` | Current public SSO verification key, for reference |
| `reference/sdm-lan-root.crt` | Current Caddy public CA for the LAN test |
| `reference/README.md` | Distinction between SSO keys and HTTPS trust |

The existing private signing key, passphrase, live `.env`, passwords and user/session
data are not included. Install the private key separately through the authorized
administration process; do not publish it with the web application.
