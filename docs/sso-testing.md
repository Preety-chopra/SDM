# OPS Registers single sign-on

## Flow and payload contract

OPS can initiate SSO directly by redirecting the signed token to
`https://<sdm-host>/sso-login?token=...`, using the existing token format.
The optional browser-start flow begins at `/sso/start`. SDM creates a random
state in the browser session and redirects to the configured `SSO_LAUNCH_URL`
with that state. If OPS includes the state in its signed token, SDM requires
the matching, fresh browser session. Both flows verify the signature, claims,
expiry and one-time token identifier before establishing the SDM session.

The production OPS endpoint must require its normal authentication and must not take
the user identity from arbitrary query parameters. The fixed user in `d.php` is only a
local simulator. No passwords or shared session cookies are exchanged. CORS changes
are unnecessary for these top-level browser redirects. SDM logout ends only SDM's session
and redirects to the same OPS Registers page used to enter SDM. The OPS link supplies
the current page URL in `/sso/start?return_to=...`; see the PHP link example in
`tools/ops-registers/README.md`. SDM accepts only URLs on the same origin (scheme,
hostname and port) as `SSO_LAUNCH_URL` and excludes the launch endpoint itself.
It also accepts a valid OPS `Referer` when no valid explicit return URL is supplied.
Browsers often omit the referrer's path, so the explicit parameter is needed to
reliably preserve the exact register path and query string. SDM keeps this destination
in the browser session through successful SSO, ignores callback/logout URL overrides,
and clears it at logout or a normal login. For a direct OPS callback, SDM can
remember a validated OPS referrer if it identifies an allowed register page.
Without an originating OPS URL, logout returns to SDM's home page.

Header: `{"typ":"JWT","alg":"RS256"}`.

| Claim | Contract |
| --- | --- |
| `userid` | Nonempty string, maximum 255 bytes; SDM username, falling back to employee number, exactly as normal login does. Leading zeroes must be preserved. |
| `station` | Nonempty string, maximum 50 bytes; the full OPS station name. SDM resolves it through the explicit local mapping described in [Local OPS station mappings](ops-station-mappings.md). It must map to an active SDM station; it does not assign roles or expand SDM permissions. |
| `time` | Required integer Unix **expiry** in seconds. Rejected at or after this instant. |
| `iat` | Required integer Unix issue time. Lifetime `time - iat` must be positive and at most `SSO_MAX_LIFETIME` (default 300 seconds). A future issue time has at most `SSO_CLOCK_SKEW` tolerance (default 30 seconds). Expiry has no grace period. |
| `exp` | Optional; when present must be an integer identical to `time`. The simulator sends both. |
| `jti` | Required unique token ID, 16–128 ASCII letters, digits, `_` or `-`. Generate a fresh ID for every launch; the simulator uses 16 random bytes encoded as hex. |
| `iss` | Exact configured `SSO_ISSUER`, default `ops-registers`. |
| `aud` | Exact configured string `SSO_AUDIENCE`, default `sdm`. |
| `state` | Optional for the existing OPS direct callback. When present, it must be the exact 64-character lowercase hexadecimal value from `/sso/start`, match the same browser session and be less than `SSO_MAX_LIFETIME` seconds old. |

Callbacks carrying a mismatched or stale state and repeated token IDs fail.
Direct callbacks with no state retain compatibility with the existing OPS token.
Only the already-configured OPS public key is used; token-supplied key URLs are ignored.
SDM never creates users or grants roles from the token. Configure users, roles, permissions,
and stations through the existing administration screens first.

## Two computers on the same LAN

Computer A runs SDM in Sail. Computer B runs the simulator and opens its own browser.
The current SDM address is `https://192.168.0.108:5252`; replace it if A's LAN IP changes.
Computer A uses Caddy for HTTPS on port 5252. The simulator on B uses HTTP on loopback.

1. On A, retain the current MySQL and Redis configuration. Set the following in `.env`:

   ```dotenv
   APP_URL=https://192.168.0.108:5252
   APP_PORT=5252
   SESSION_DOMAIN=null
   SESSION_SECURE_COOKIE=true
   SESSION_SAME_SITE=lax
   SSO_LAUNCH_URL=http://127.0.0.1:8080/d.php
   SSO_ISSUER=ops-registers
   SSO_AUDIENCE=sdm
   SSO_MAX_LIFETIME=300
   SSO_CLOCK_SKEW=30
   ```

   The loopback launch address is intentional: the **browser on B** follows it; SDM
   does not make a server-to-server request to that address. This setting is only
   for the simulator. For OPS deployment, configure its authenticated launch URL.

2. Put the matching public key at A's `storage/app/keys/public_key.pem`. SDM never needs
   the private key. If using `SSO_PUBLIC_KEY_PATH`, give an absolute **container** path.
   Preserve any existing public key before configuring a dedicated test pair. Derive
   public output on B if necessary (the command does not print the private key):

   ```powershell
   openssl pkey -in C:\sso-test\keys\private_key.pem -pubout -out C:\sso-test\ops_test_public.pem
   ```

3. From the project in a Sail-capable shell on A, run:

   ```bash
   ./vendor/bin/sail up -d
   ./vendor/bin/sail artisan config:clear
   ./vendor/bin/sail artisan route:list --path=sso
   ```

   On this Windows setup, if WSL only contains Docker Desktop and cannot run Sail's
   shell script, the equivalent command against the existing Sail service is:

   ```powershell
   docker compose exec -T laravel.test php artisan config:clear
   docker compose exec -T laravel.test php artisan route:list --path=sso
   ```

4. On B, check connectivity:

   ```powershell
   Test-NetConnection 192.168.0.108 -Port 5252
   ```

   Open `https://192.168.0.108:5252/login`. If inaccessible, check A's Windows firewall,
   private network profile, and Wi-Fi client isolation. Allow only the SDM application
   port for the trusted subnet. Do not expose MySQL or Redis for this test.

   Caddy's `tls internal` certificate requires its public root CA to be trusted on B.
   Export the public certificate on A (this does not export a private key):

   ```powershell
   Set-Location C:\Project\sdm
   docker compose cp caddy:/data/caddy/pki/authorities/local/root.crt tmp/sdm-lan-root.crt
   ```

   Copy that file to `C:\sso-test\sdm-lan-root.crt` on B, then run on B:

   ```powershell
   certutil -user -addstore Root "C:\sso-test\sdm-lan-root.crt"
   ```

   Restart Chrome or Edge and verify the HTTPS login URL. This CA certificate is
   separate from the public/private RSA key pair used to sign SSO tokens.

5. Copy `tools/sso-test/public/d.php` to `C:\sso-test\public\d.php` on B. Place the
   private key at `C:\sso-test\keys\private_key.pem`, outside `public`. The script refuses
   a key inside its document root and refuses non-loopback clients. It can be opened
   only in the browser on B, even though SDM is on another machine.

6. In PowerShell on B, configure and start the temporary server:

   ```powershell
   $env:SSO_TEST_SDM_URL = 'https://192.168.0.108:5252'
   $env:SSO_TEST_PRIVATE_KEY = 'C:\sso-test\keys\private_key.pem'
   $env:SSO_TEST_USERID = 'sm02'
   $env:SSO_TEST_STATION = 'SHAHEED STHAL (NEW BUS ADDA)'
   php -m | Select-String openssl
   php -S 127.0.0.1:8080 -t C:\sso-test\public
   ```

   Optional variables are `SSO_TEST_ISSUER`, `SSO_TEST_AUDIENCE`, and
   `SSO_TEST_KEY_PASSPHRASE` for an encrypted key. Do not commit or share a populated
   secret configuration. The script defaults to a five-minute token lifetime.

7. On B, open `http://127.0.0.1:8080/d.php` in a fresh browser session. It redirects
   through SDM's start endpoint, returns to the simulator with state, signs the token,
   and returns to SDM. A Station Controller should land on `/sdm-memos/create`;
   other users land on `/dashboard`. Refresh and navigate to verify persistence.
   Synchronize both computers' clocks.

   A previously diagnosed failure had B's issue time about 60 seconds ahead of A.
   The configured future-clock tolerance is 30 seconds. Use Windows Date & time's
   **Sync now**, then open the initial simulator URL again to generate a fresh token.

8. Stop B's temporary server with Ctrl+C after testing. Do not deploy the simulator
   or make it a public OPS endpoint.

## Replace the simulator with OPS Registers

1. Give the OPS developer `tools/ops-registers/public/sdm-sso.php` and
   `tools/ops-registers/README.md` (also packaged in `tmp/ops-registers-sso.zip`).
2. Deploy the core PHP endpoint as `https://YOUR-OPS-HOST/sso/sdm-sso.php`.
   Configure its OPS bootstrap path, SDM HTTPS base URL, and existing private-key path.
   Store that private key on the OPS server outside the web root. SDM retains its
   matching public key. Follow the README to map the four actual OPS session/auth values:
   authenticated status, enabled status, SDM-compatible user identifier, and authorized
   station code. The policy allows every authenticated, enabled OPS user to launch SDM;
   it does not require a separate OPS SDM-access flag.
3. Create/enable the appropriate local accounts in SDM and assign their roles there.
   OPS's signed `userid` must match SDM's username or employee number. SDM checks its
   own enabled status, station and per-action policies; roles are not imported from OPS.
4. Add the OPS link with its current page's encoded `return_to` URL, using the PHP
   example in `tools/ops-registers/README.md`.
   Use the same SDM hostname in this link, SDM's `APP_URL` and OPS's `SDM_BASE_URL`.
5. Change SDM's `SSO_LAUNCH_URL` to `https://YOUR-OPS-HOST/sso/sdm-sso.php` and clear
   configuration with `docker compose exec -T laravel.test php artisan config:clear`
   (or the equivalent Sail command). Retain the working HTTPS/session configuration.
6. Test from an ordinary browser logged into OPS. The state round trip goes from
   SDM to the authenticated OPS endpoint and back to SDM's token callback. If the OPS
   session has expired, the example asks the user to sign in and launch SDM again.
7. Once this flow is verified, stop B's simulator and disable its background/autostart
   setup if one was created. Normal client computers then need only a browser and
   trust in SDM's HTTPS certificate; they do not run PHP or hold the SSO private key.

## Production configuration and diagnosis

Use HTTPS for SDM and OPS, `SESSION_SECURE_COOKIE=true`, and a host-only SDM cookie
(`SESSION_DOMAIN=null`). Outside `local` and `testing`, the SSO service refuses HTTP
requests and HTTP launch URLs. Keep the shared Redis cache available for atomic
single-use token consumption; do not switch to a per-process cache or flush the cache
during active SSO flows. Configure request/access logs and monitoring to redact the
`token` query parameter on both applications and their proxies. Token payloads are
signed, not encrypted. Plan coordinated public-key rotation with OPS.

The two SSO routes return no-store and no-referrer headers. The diagnostic route
`/sso-session-check` and the unused loose `sso.php` script have been removed.
The application audit log records `sso.login` and `sso.failed`, with safe reason codes
and station ID, alongside existing `auth.login`/`auth.logout` events. It does not record
token contents, state, signing keys, or session IDs.

- **401**: inspect the audit reason (invalid claims/signature, expired token, missing
  browser state, unknown or disabled user, inactive station, or already-used token).
  Start again from `/sso/start`; never edit and replay a previous token URL.
- **429**: the start and callback routes share a 30-request-per-minute limit per
  client IP (for authenticated users Laravel may use the authenticated user instead).
  Consider the expected load behind shared network addresses before deployment.
- **503**: check the configured launch URL and the readable matching RSA public key.
- **403 after login**: inspect SDM's existing role and permission rules.

Automated regression tests use ephemeral generated test keys and the existing isolated
testing database. They never read your private key or modify the development database:

```bash
./vendor/bin/sail artisan test tests/Feature/Auth/SsoAuthenticationTest.php
./vendor/bin/sail artisan test tests/Feature/Auth
```
