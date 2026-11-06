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
