# Public reference material

`sdm-public-key.pem` is the current SDM SSO verification public key. OPS signs with
the corresponding existing private key. If that private key changes, coordinate
replacement of SDM's configured public key. No private signing key is in this package.

`sdm-lan-root.crt` is the current **public** Caddy root CA certificate for the LAN
test at `https://192.168.0.108:5252`. It is a separate key/certificate system from SSO.
On an authorized Windows LAN test client, copy this certificate to
`C:\sso-test\sdm-lan-root.crt` and import it for the current user:

```powershell
certutil -user -addstore Root "C:\sso-test\sdm-lan-root.crt"
```

Restart Chrome or Edge afterwards. Use this CA only for trusting the known SDM LAN
server. A production/corporate trusted HTTPS certificate can replace the LAN CA
setup. The SSO signing public key must not be imported as an HTTPS root certificate.

These public files are references captured when this package was built. Re-export
the appropriate public material if keys or the Caddy CA are rotated later. Keep all
private signing keys, HTTPS private keys, passphrases and live `.env` files separate.
