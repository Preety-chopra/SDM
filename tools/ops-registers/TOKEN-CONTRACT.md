# SDM token contract

Transport is an HTTPS browser redirect to the fixed SDM endpoint:

```text
https://192.168.0.108:5252/sso-login?token=<URL-encoded-JWT>
```

Start each login at SDM `/sso/start`. SDM creates a state in its own session and
redirects to the configured authenticated OPS endpoint with `?state=...`. OPS signs
that exact value and redirects the same browser back to SDM. SDM does not use the
OPS session cookie, and OPS does not need access to SDM's database.

## Header and signature

```json
{"typ":"JWT","alg":"RS256"}
```

Encode header and payload JSON as unpadded Base64URL. Sign the bytes
`encodedHeader + "." + encodedPayload` using the configured RSA private key and
SHA-256. The final token is `encodedHeader.encodedPayload.encodedSignature`.
The supplied PHP file implements this using PHP OpenSSL, without another package.

## Payload

| Field | Required value |
| --- | --- |
| `userid` | Nonempty string up to 255 bytes, matching SDM username or employee number. Usernames take priority over employee-number fallback. Preserve leading zeroes. |
| `station` | Nonempty string up to 50 bytes, matching an active SDM station code. OPS must validate the user's right to select that station. |
| `time` | Integer Unix expiry in seconds. The supplied endpoint uses `time() + 300`. |
| `iat` | Integer Unix issue time. It must not exceed SDM's current time by more than 30 seconds by default. |
| `exp` | Optional; when supplied, must be an integer identical to `time`. The endpoint includes it. |
| `jti` | Fresh unique ID per issuance, 16-128 ASCII letters/digits/underscore/hyphen. The endpoint uses 16 random bytes encoded as 32 hex characters. |
| `iss` | Exact string `ops-registers`, matching SDM `SSO_ISSUER`. |
| `aud` | Exact string `sdm`, matching SDM `SSO_AUDIENCE`. |
| `state` | Exact 64 lowercase hex characters supplied by SDM for the same browser session. |

`time` is expiry, not the current time. Lifetime `time - iat` must be positive and
at most 300 seconds by default. Tokens are rejected at or after expiry, with no
expiry grace period. SDM consumes token IDs once through its shared cache; reissue
a token instead of replaying a previous callback URL.

The state must match the pending SDM session and be younger than 300 seconds by
default. OPS validates the shape; SDM validates ownership and age. Role names,
permissions, passwords, and SDM database primary keys are not required token fields.
SDM loads its account's local roles and permissions after identifying the user.

## Responses and logging

Both the OPS endpoint and SDM SSO routes use no-store/no-referrer response headers.
Keep token-bearing URLs out of access logs, proxy debug output, and monitoring.
Connect OPS's audit helper to its durable audit mechanism. The endpoint's fallback
logs event names and safe identity/station context, never the token or key.

SDM logout can return the browser to the initiating OPS register page when its
homepage link supplies a validated `return_to`. This value is handled by SDM and is
not an extra token claim. SDM logout ends SDM's session, not the OPS session.
