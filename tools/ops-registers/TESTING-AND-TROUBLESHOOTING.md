# Acceptance tests and troubleshooting

## Activation checklist

- [ ] OPS endpoint is served over HTTPS with a trusted certificate.
- [ ] Real OPS bootstrap/session/account checks are connected; no hardcoded user.
- [ ] Every authenticated, enabled OPS user can launch without an extra access flag.
- [ ] OPS signs only the logged-in identity and authorized current station.
- [ ] The identifier matches an enabled local SDM username/employee number.
- [ ] SDM roles and feature permissions are assigned through SDM administration.
- [ ] Private key is readable by OPS's PHP account and outside the web root.
- [ ] SDM has the matching public key.
- [ ] Homepage link goes to SDM `/sso/start` using the configured SDM hostname.
- [ ] SDM `SSO_LAUNCH_URL` points to the deployed OPS endpoint, not localhost.
- [ ] SDM configuration cache is cleared and both servers' clocks are synchronized.
- [ ] Browser reaches the expected role-specific page and stays logged in on refresh.
- [ ] Missing or disabled SDM users are rejected.
- [ ] Signed-out or disabled OPS users cannot obtain a token.
- [ ] Inactive/unknown stations, invalid signatures/state and expired/reused tokens fail.
- [ ] An authenticated SDM user receives 403 for an action they lack permission to use.
- [ ] When used, register-specific `return_to` returns to that OPS page on SDM logout.
- [ ] Token query strings are redacted from request/proxy/monitoring logs.
- [ ] Computer B's simulator/background task is retired after actual OPS acceptance.

## What SDM checks

SDM verifies the token signature/header, issuer/audience, timestamp rules, browser
state, matching enabled local user, active station, and single-use token ID. After
sign-in, its controllers/policies enforce the requested feature's permissions.
An enabled local account can authenticate without a separate global access flag;
SSO does not grant it any missing role or action permission.

## OPS endpoint status codes

| Status | Meaning |
| --- | --- |
| 302 | Start a fresh SDM flow when state is absent, or send a freshly signed token to SDM |
| 400 | Invalid state format; launch again from the homepage |
| 401 | OPS login missing/expired; sign in and click Open SDM again |
| 403 | OPS account disabled or user/station information unavailable |
| 405 | Endpoint requires GET |
| 503 | Check bootstrap/configuration, PHP OpenSSL, readable private key, and safe audit reason |

## SDM failures

| Result/reason | Check |
| --- | --- |
| `invalid_signature` | OPS private key corresponds to SDM's configured public key |
| `invalid_expiry` | Integer timestamps; time equals expiry; lifetime <=300 seconds; clocks synchronized; exp equals time |
| `invalid_browser_state` | Start through SDM, stay in the same browser/SDM hostname, allow its secure cookie, complete before state expiry |
| `user_unavailable` | Exact username/employee-number mapping and enabled SDM account |
| `station_unavailable` | Station-code mapping and active SDM station |
| `token_already_used` | Start again to issue a fresh token |
| 429 | SSO routes share a namespaced 30-request-per-minute throttle by Laravel's request signature |
| 403 after login | Check SDM role, feature permission, record assignment and workflow rules |

Inspect audit reason codes instead of copying token URLs into support messages.
The successful SDM audit events include `auth.login` and `sso.login`.

## Local test issues already encountered

- SDM port 5252 is HTTPS; the simulator's localhost port 8080 is HTTP.
- Caddy's local CA must be trusted on each LAN client using that certificate.
- A PHP server that is stopped cannot serve `http://127.0.0.1:8080/d.php`.
- Changing environment variables does not update an already-running PHP process.
- Computer B's clock previously ran about 60 seconds ahead, exceeding the allowed 30.
- A normal OPS client will not need the local simulator or PHP after cutover.

## Automated verification supplied by the SDM project

`tests/Feature/OpsSdmEndpointTest.php` exercises the core PHP endpoint using an
isolated fixture, temporary private keys, and SDM's real token verifier. Related
tests cover SDM sessions, rejection cases, authorization and the simulator. These
tests do not access the real OPS database or establish its actual session-field names.

When running from the current Windows SDM checkout, the isolated endpoint checks are:

```powershell
docker compose exec -T laravel.test php vendor/bin/phpunit --colors=never --no-progress tests/Feature/OpsSdmEndpointTest.php
```
