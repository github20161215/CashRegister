# Vendor license public keys

Place the authorized vendor Ed25519 public-key set here:

```json
{"lsf-license-2026":"<base64 raw 32-byte public key>"}
```

- This file is **not committed** (`.gitignore`); it is supplied by the authorized
  packaging/signing step.
- `stage-app.ps1` copies it to `offline/staging/server/license/public-keys.json`.
- `setup.iss` must ship it to `{app}\server\license\public-keys.json`.
- `initialize-instance.php` fails closed when no valid key is present, and writes
  the key set into the ACL-protected `offline.env` as
  `LICENSE_PUBLIC_KEYS_JSON`.

## Test key must never ship

`off04-test-key` is a **test-only** trust anchor. It must not appear in any
package delivered to a customer or used for business license signing.

Before building a release package, run:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/check-release-keys.ps1
```

The gate exits with code 2 when the key file is missing, malformed, or contains
`off04-test-key` / any key id containing a `test` segment. `-AllowTestKey` is
only for local staging and test builds; a release package must pass without it.
Production delivery requires the vendor production key set in this file.
