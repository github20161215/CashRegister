# OFF-06 backup / restore / diagnostics


> **Status: OFF-06 Codex conditional pass.** Code-level blockers are closed and
> the OFF-06 code is frozen. OFF-08 mandatory gates: real installed Windows
> service stop/start, elevated scheduled-task registration, an actual 03:30
> trigger, and A10.1 clean-VM/off-machine-media disaster recovery.

## Exclusion contract

`exclusions.json` is the mandatory path blacklist for every backup and diagnostic bundle.
The tools must fail closed if any of these paths would be included:

- `config/mysql-root.txt`
- `config/admin-initial-password.txt`
- `license/clock.key`
- `backups/backup.key`

`backup-instance.php` copies only the explicit config allowlist and scans the extracted
container again; `clock.key` stays on the machine (same-machine restore uses the current
DPAPI key to re-sign the restored clock anchors), and `backup.key` never leaves
`%ProgramData%\Lishoufu\backups`.

## Encrypted container

`backup-instance.php` creates a `.lsfbak` container:

```text
"LSFBAK1\n" | 4-byte header length | header JSON | chunk records
```

- Payload: `tar` of `db/<db>.sql`, `config/offline.env`, `config/server.json`,
  `config/installation.json`, `license/clock.state`, `uploads/**`,
  `manifest.json`, `SHA256SUMS`.
- Payload encryption: AES-256-GCM, 1 MiB chunks, random 32-byte DEK, random 4-byte
  nonce prefix + 8-byte chunk index. The header JSON bytes are AEAD associated data.
- Recipients:
  - `local-dpapi`: DEK AES-GCM-wrapped by the 32-byte `backup.key` file
    (DPAPI `LocalMachine` protected, never in the container); deleting or
    replacing `backup.key` invalidates local unwrap;
  - `argon2id`: recovery passphrase → 32-byte KEK → wrapped DEK. The header records
    a 16-byte salt, `v=19`, `m=65536 KiB`, `t=3`; libsodium exposes no parallelism
    parameter, so `parallelism=1` is recorded and enforced.
  - `vendor-x25519`: DEK sealed to a vendor-signed recovery-recipient document
    (`crypto_box_seal`); the document is re-verified on restore with the vendor
    Ed25519 public keys.
- Local-only backups (no passphrase) are marked `local-only` and must not leave the
  machine. Portable/off-site backups require `--recovery-passphrase-file`.

```powershell
php.exe -c C:\Lishoufu\server\php\php.ini C:\Lishoufu\server\scripts\backup-instance.php `
  --install-root=C:\Lishoufu --data-root=C:\ProgramData\Lishoufu `
  --recovery-passphrase-file=C:\secure\passphrase.txt --json

php.exe -c C:\Lishoufu\server\php\php.ini C:\Lishoufu\server\scripts\backup-instance.php `
  --data-root=C:\ProgramData\Lishoufu --container=<file>.lsfbak --verify `
  --recovery-passphrase-file=C:\secure\passphrase.txt --extract-to=C:\temp\verify --json
```

`backup-instance.ps1` is the installed wrapper. It also accepts
`-VendorRecipientFile`, `-VendorPublicKeysFile` and
`-VendorRecoveryPrivateKeyFile` for the vendor recovery path.

## Scheduled and manual backups

`backup-scheduled.ps1` runs one backup and then retention:

```powershell
# 03:30 task entry (installer registers this)
C:\Lishoufu\server\scripts\backup-scheduled.ps1 -InstallRoot C:\Lishoufu `
  -DataRoot C:\ProgramData\Lishoufu -Trigger scheduled

# manual "backup now" entry
C:\Lishoufu\server\scripts\backup-now.ps1 -InstallRoot C:\Lishoufu `
  -DataRoot C:\ProgramData\Lishoufu -Json
```

- Scheduled containers go to `backups\daily`; manual containers go to
  `backups\manual` (never pruned automatically).
- The first scheduled backup of each ISO week is copied to
  `backups\weekly\Lishoufu-backup-week-<year>-W<week>.lsfbak`.
- Retention keeps 7 daily + 4 weekly containers. Only strict
  `Lishoufu-backup-YYYYMMDD-HHMMSS.lsfbak` / weekly names are ever deleted;
  `backup.key`, manual files and any other file are untouched.
- If `config\recovery-recipient.json` (the vendor-signed public recipient
  document) exists, the scheduled/manual container is `portable`; otherwise it
  is `local-only` and must stay on the machine.
- Each run writes `diagnostics\backup-report.json`, a per-run report under
  `backups\reports`, and appends a redacted line to
  `backups\backup-history.jsonl`.

Register/inspect/remove the 03:30 SYSTEM task:

```powershell
C:\Lishoufu\server\scripts\backup-schedule.ps1 -Action Register  -InstallRoot C:\Lishoufu -DataRoot C:\ProgramData\Lishoufu
C:\Lishoufu\server\scripts\backup-schedule.ps1 -Action Status    -InstallRoot C:\Lishoufu -DataRoot C:\ProgramData\Lishoufu
C:\Lishoufu\server\scripts\backup-schedule.ps1 -Action Unregister -InstallRoot C:\Lishoufu
```

`-DryRun` prints the task definition without registering it. The task starts
when available, ignores overlapping starts, and has a one-hour execution
limit; the shared `maintenance.lock` remains the final concurrency guard.

The local-only `LishoufuSvc` also exposes `POST http://127.0.0.1:8082/backup/now`
with a manager/owner Bearer token and an empty JSON body. It runs the fixed
`backup-now.ps1` path and returns the report; request-supplied paths are
rejected. LAN clients cannot reach this loopback listener.

## Diagnostics bundle

`diagnose-instance.ps1` / `diagnose-instance.php` build
`diagnostics\Lishoufu-diagnostics-<run>.zip`:

- `summary.json` — product/installation, config *presence flags*, env key
  names, PHP extensions, time, disk, TCP probes.
- `system.json`, `services.json`, `ports.json`, `health.json` — Windows
  service states, listeners for 8081/8082/9000/3306/9100, LishoufuSvc health.
- `license.json` — database/license status, entitlements, seats, clock anchors,
  device counts and schema compatibility. No tokens, signatures or payloads.
- `backups.json` — container inventory with header metadata only (mode, keyId,
  payload hash); no decryption or key material.
- `logs/**` — size-capped tails from ProgramData/nginx logs, redacted for
  passwords, tokens, Bearer values and known offline.env secrets; UTF-16 logs
  are normalized before redaction.
- `exclusions.json`, `scan.json`, `manifest.json`, `SHA256SUMS`.

The finished tree is scanned again; generation fails and removes the bundle if
any forbidden name (`offline.env`, `mysql-root.txt`,
`admin-initial-password.txt`, `clock.key`, `backup.key`) or unredacted
credential pattern remains. Killed runs leave only redacted staging and a
temp zip; the next locked run removes both.

## Controlled restore while services are running

`restore-with-services.ps1` is the required restore entry on an installed
machine. MySQL stays online; the wrapper:

0. takes an exclusive `backups\restore-control.lock` (FileShare.None) before
   reading state and holds it through the whole restore/restart cycle;
1. atomically creates `backups\maintenance.flag` with a one-time token and the
   pre-restore service states (File.Move create-new; never Test-Path+overwrite);
2. stops `LishoufuWeb`, `LishoufuPHP` (PHP-CGI), `LishoufuPrintWorker` and
   `LishoufuSvc`, then verifies every state is exactly `Stopped` or `Missing`;
3. invokes `restore-instance.php` with `--maintenance-token=<token>`;
4. on success, failure or rollback, restarts exactly the services that were
   originally running and verifies every service is back to its exact prior
   state; only then removes the flag. A restart failure keeps the flag and
   writes `restartFailed`, `restartErrors`, `originallyRunning`,
   `servicesBefore`, `servicesAfterRestart` and `coreExitCode` for diagnosis.

```powershell
C:\Lishoufu\server\scripts\restore-with-services.ps1 -InstallRoot C:\Lishoufu `
  -DataRoot C:\ProgramData\Lishoufu -Container D:/media/backup.lsfbak `
  -RecoveryPassphraseFile D:\media\passphrase.txt -Json
```

The core accepts only exact `Stopped` or `Missing` states; `Running`,
`StartPending`, `StopPending`, `Paused` and `Unknown` all fail closed. When the
services are installed it also requires the wrapper's token and a valid
`maintenance.flag` whose `servicesAfterStop` contains only `Stopped`/`Missing`.
`backup-instance.php`, `backup-scheduled.ps1` (scheduled and manual) and
`backup-retention.php` all refuse while `maintenance.flag` exists.
`restore-with-services.ps1 -RecoverOnly` is the controlled crash-recovery
entry.

Test evidence: `test-restore-service-control.ps1` (33 checks) uses a fake
service helper and fake restore core to cover success, core failure, a service
that will not stop, originally-stopped services, two concurrent wrappers
(loser cannot restart or delete the winner's flag), restart failure retaining
the flag with details, stale flags, and maintenance blocks for
scheduled/manual/retention/backup-instance.

## Implemented in this slice

- `backend-interface-yii2.0.55/services/backup/BackupContainer.php`
- `offline/scripts/backup-instance.php` / `.ps1`
- `offline/scripts/backup-retention.php`
- `offline/scripts/backup-scheduled.ps1`, `backup-schedule.ps1`, `backup-now.ps1`
- `offline/scripts/diagnose-instance.php` / `.ps1`
- `offline/services/config-service.php` — local `POST /backup/now`
- `offline/scripts/test-backup-container.ps1` (79 checks, includes the live-DB
  diagnostics bundle and a real 8-container scheduled-retention chain)
- `offline/scripts/test-restore-matrix.ps1` (85 checks, includes exact-state gate checks)
- `offline/scripts/test-restore-service-control.ps1` (33 checks)
- `offline/scripts/restore-with-services.ps1`
- `offline/scripts/test-diagnostics.ps1` (54 checks)
- `offline/scripts/test-backup-schedule.ps1` (29 checks)
- `offline/scripts/test-backup-now-http.ps1` (19 checks)
- `offline/scripts/restore-instance.php`
  - same/new-machine auto detection (id + >=2 fingerprint components);
  - same-machine: business data + current license/device/revocation tables,
    clock `max(before, restored, system)` with current-key HMAC, config restore
    only when target DB equals the backup DB;
  - new machine: business data only; licenses/entitlements/devices inactive,
    clock/trial/rental/revocation tables cleared, cashier/KDS/H5/orderKey/
    device_binds/table-QR/print-heartbeat credentials cleared;
  - both modes revoke cashier/KDS tokens, device_binds, H5 sessions, orderKeys,
    table QR tokens and print heartbeats;
  - installed migrations manifest compared before any DB change; old/new schema
    backups rejected;
  - pre-restore DB/config/clock/uploads rollback tree + `restore.journal.json`,
    failure rollback and `--recover-only` crash recovery;
  - shared `maintenance.lock` and no-journal temp cleanup.

Automated matrices cover normal/portable/local-only backups, backup.key
delete/recreate/replace/corrupt, wrong passphrase/tamper, vendor materials,
backup/restore kill stages, concurrency, same/new restore HTTP license/business/
export/clock, credential revocation, old-schema rejection, diagnostics
redaction/exclusion scans, a real 8-container 7+4 retention chain, the
03:30 task definition, controlled service-stop restore, manual backup reports,
the loopback `/backup/now` route and the authenticated boss
`backup-now`/`backup-status` routes.

The boss/license page now has a "back up now" button that calls the normal
authenticated `tblgoods/backup-now` route; the request cannot select a script or
path. OFF-06 code is frozen at Codex conditional pass. OFF-08 mandatory gates:
real installed Windows service stop/start, elevated scheduled-task
registration, an actual 03:30 trigger, and A10.1 clean-VM/off-machine-media
disaster recovery (wrong passphrase/tamper, vendor recovery material,
new-license import).
The OFF-07 updater must call `backup-instance.ps1` before replacing files; that
pre-upgrade hook is tracked with the updater work.
