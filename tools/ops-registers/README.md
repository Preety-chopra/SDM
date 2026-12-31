# Core PHP OPS Registers integration

Share `public/sdm-sso.php` with the OPS developer. It is a standalone PHP endpoint
(PHP 8.3+ with OpenSSL); it does not require Laravel, Composer, or another package.
The OPS-specific session mapping must be adapted before deployment.

Start with `ACTIVATION.md` for the complete cutover checklist and package inventory.
`TOKEN-CONTRACT.md` documents the exact claims, `configuration/` supplies setting
examples, `examples/` contains homepage-link snippets, and
`TESTING-AND-TROUBLESHOOTING.md` lists acceptance checks and error reasons.

1. Put the endpoint at the OPS web path `/sso/sdm-sso.php` and serve OPS over HTTPS.
   Enforce HTTPS at its web server; do not trust arbitrary forwarded-protocol headers
   in PHP. Use OPS's existing secure session configuration and login/session-ID rotation.
2. Configure these environment variables for the OPS PHP web-server process, or replace
   the four assignments at the top of the endpoint with server-owned configuration:

   ```dotenv
   SDM_BASE_URL=https://192.168.0.108:5252
   OPS_SSO_BOOTSTRAP_PATH=/absolute/path/to/ops/includes/bootstrap.php
   SDM_SSO_PRIVATE_KEY_PATH=/outside/webroot/ops-sdm-private_key.pem
   SDM_SSO_KEY_PASSPHRASE=
   ```

   Use actual Windows or Linux paths for the OPS server. A core PHP file does not
   automatically load a `.env` file: use OPS's existing configuration loader or set
   real PHP process environment variables. `OPS_SSO_BOOTSTRAP_PATH` itself must be
   configured in the PHP process environment or assigned directly in the PHP file.
   The bootstrap path is required and must
   load OPS session settings/authentication without producing HTML or debug output.
   It may load the existing database connection needed to check live permissions.
3. Adapt the explicitly marked integration section to OPS's real session/database API.
   The sample expects server-owned session keys:

   | Session key | Meaning |
   | --- | --- |
   | `logged_in` | Boolean `true` only after successful OPS authentication |
   | `is_enabled` | Boolean `true` for a currently enabled account |
   | `user_id` | Identifier matching an SDM username or employee number |
   | `station_code` | Current station code which the user is permitted to use |

   Policy: every authenticated, enabled OPS user may launch SDM. No separate OPS
   `can_access_sdm` flag or permission is required. The endpoint derives this decision
   from authentication and enabled status. SDM still requires a matching enabled local
   account and an active station; its existing policies authorize each page/action.
   SSO does not grant SDM roles or bypass those policies.

   The bootstrap/auth layer must check current account status and rights, including
   permission to use the selected station. Do not populate these values from arbitrary
   query/form input. Do not merely set access flags to true in this endpoint. If OPS
   has an internal numeric user primary key, map it to SDM's username or employee number
   here unless it already matches. IDs with leading zeroes should stay strings.
   Missing or false flags deliberately refuse token issuance. An expired OPS session
   receives 401; the user must sign in to OPS and launch SDM again.
4. Install the existing private key on the OPS server, outside every publicly served
   directory, readable only by its PHP service account. SDM needs the matching public
   key at `storage/app/keys/public_key.pem`. The HTTPS certificate keys are separate
   from these SSO signing keys. Never distribute the SSO private key to browsers.
5. Add this link on the logged-in OPS register pages. Use OPS's configured, trusted
   public origin in place of `https://YOUR-OPS-HOST`; do not build it from the incoming
   Host header. The path and query string come from the current page automatically:

   ```php
   <?php
   $opsPageUrl = 'https://YOUR-OPS-HOST'.($_SERVER['REQUEST_URI'] ?? '/');
   $sdmLaunchUrl = 'https://192.168.0.108:5252/sso/start?'.http_build_query(
       ['return_to' => $opsPageUrl], '', '&', PHP_QUERY_RFC3986,
   );
   ?>
   <a href="<?= htmlspecialchars($sdmLaunchUrl, ENT_QUOTES, 'UTF-8') ?>">Open SDM</a>
   ```

   SDM remembers this page for that browser session and returns to it after logout.
   Its scheme, hostname and port must match SDM's configured `SSO_LAUNCH_URL` origin.
   Do not pass the SSO signing endpoint as the return page: that would sign in again.
   Existing plain links can use an OPS referrer when available, but browsers may
   send only the origin; `return_to` preserves the exact register and its filters.

6. On SDM change `SSO_LAUNCH_URL` from the local simulator to the real OPS endpoint:

   ```dotenv
   SSO_LAUNCH_URL=https://YOUR-OPS-HOST/sso/sdm-sso.php
   SSO_ISSUER=ops-registers
   SSO_AUDIENCE=sdm
   ```

   Clear SDM's configuration cache afterwards. Use the final trusted SDM hostname in
   the homepage link and `SDM_BASE_URL` when deploying outside the current LAN test.
7. Keep clocks synchronized. The endpoint signs a fresh RS256 token with integer
   expiry `time = iat + 300`, identical `exp`, random `jti`, exact issuer/audience, and
   the state supplied by SDM. SDM requires this state in the same browser session;
   do not bypass the `/sso/start` round trip. State is only format-checked by OPS;
   SDM checks its ownership and age. Direct endpoint visits start a fresh SDM flow.
8. Connect the endpoint's `audit()` helper to OPS's existing durable audit logger.
   Its fallback uses structured PHP `error_log`. The successful event includes user
   and station; failures use safe reason codes. Keep logs access-controlled. Redact
   token query strings in OPS/SDM web-server, proxy, monitoring, and access logs.

Verify that a valid enabled user can launch SDM without an extra OPS access flag,
a signed-out/disabled OPS user cannot receive a token, malformed state is rejected, the authorized station is used,
and SDM rejects reused or expired tokens. The SDM repository's endpoint test runs
against a temporary OPS session fixture and ephemeral keys; it does not verify the
real OPS authentication adapter or its database permissions.
