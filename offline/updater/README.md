# OFF-07 updater — Foundation Hardening + Phase 2

**Authorized implementation — Foundation Hardening and Phase 2 complete; Phase 2 acceptance pending. Not release-ready.**
The decision freeze is `FROZEN` and Phase 2 is authorized by
`USER-AUTHORIZATION-2026-11-01-OFF07-PHASE2` in
`offline/config/off-07-decision-freeze.json`; freeze SHA-256 is
`8f13e160d69ed6d7fe8d4aeae0bb935eba7f2421d46e48e8fea0b9242cd43bb5`.
Do not deploy or use this against a production store yet.

The earlier unauthorized batch is retained as an OFF-07 pre-research prototype;
the Foundation Hardening and Phase 2 work below is the authorized increment.

## Implemented

### Signing, package, path and journal foundations

- RFC 8785/JCS canonicalizer:
  - full Appendix B IEEE-754 number vectors;
  - byte-for-byte cross-check against `canonicalize@5.1.0`, including the RFC
    Appendix B sample;
  - duplicate-key, BOM, unpaired-surrogate and NaN/Infinity rejection.
- Ed25519 signing/verification (BouncyCastle.Cryptography 2.4.0) and key ring
  validation, with positive, tampered-message and wrong-key tests.
- Manifest models and validation: server/web/cashier roots, traversal, ADS,
  reserved names, trailing dot/space, case-insensitive duplicates, migration
  subset/hash/size, deletion conflicts, and version/sequence checks.
- ZIP package verification: D08 limits, ZIP64 and abnormal archive rejection,
  manifest.sig over JCS bytes, SHA256SUMS.sig over raw sums, exact file set,
  zip-slip protection and re-hash verification.
- Package builder for test/development packages.
- `installed.json` + `installation.json` mirror, atomic writes, conflict
  fail-closed.
- Upgrade/restore locks, atomic `maintenance.flag`, top/file/migration journals
  with prev snapshots and child SHA-256 hashes.
- Journal replace uses a verified temp file plus atomic rename. A process-kill
  test confirms the live top journal is not lost.
- File transaction: before/after hashes, rollback copies, create/replace/delete,
  rollback and process-kill recovery.
- FastCGI golden request/parser, PHP/Web/Svc HTTP probes, MySQL `SELECT 1` and
  PrintWorker heartbeat probes.
- OFF-06 backup invoker with absolute PowerShell path, script root/name
  allowlist, container existence/SHA-256/size/mode validation, mandatory
  portable vendor recipient, and a post-backup verify call.
- PackageTool `keygen` requires `--test-only`, restricts private keys to the
  current user+SYSTEM, and is published outside the production updater path.

### Phase 2: database snapshot, migrations and orchestrator

- Raw MySQL snapshot service:
  - fixed `server/mysql/bin/mysqldump.exe` / `mysql.exe` paths;
  - `--single-transaction --routines --triggers --events
    --set-gtid-purged=OFF --no-tablespaces`;
  - temporary credentials file created with a restricted ACL and deleted on
    every path;
  - dump file ACL-restricted, SHA-256 and size recorded, raw dump retained under
    the data root as a same-machine rollback image;
  - restore verifies dump size/SHA-256 before feeding it to `mysql.exe`.
- Migration runner:
  - executes only `manifest.migrations` in manifest order;
  - re-verifies every migration size/SHA-256 against the extracted package;
  - records/checks `schema_migrations` using the installer basename convention;
  - rejects checksum conflicts;
  - writes migration journal pending/applied states around each migration;
  - fixed metadata SQL templates; no caller-supplied SQL.
- `UpgradeOrchestrator` implements the full sequence:
  - acquire both control locks;
  - record original service states and stop the fixed business-service order;
  - run the OFF-06 backup and validate its container before creating
    `maintenance.flag`;
  - atomically create the flag;
  - dump the database with SHA-256;
  - apply migrations in order;
  - apply the verified file transaction;
  - save state and mirror;
  - start only originally running services in the fixed order with readiness;
  - mark completion and clear the flag.
- Exact database object rollback:
  - captures tables/views/procedures/functions/triggers/events before the dump;
  - after a raw dump restore, drops objects missing from that inventory and
    verifies the final object set matches the pre-upgrade inventory.
- Failure handling:
  - restores the raw database dump and exact object inventory;
  - rolls back the file transaction;
  - restores previous `installed.json`/`installation.json` from a state backup;
  - clears the flag only after rollback succeeds;
  - restarts originally running services;
  - leaves a `rollback-failed`/`manual-recovery` journal and flag when rollback
    cannot complete.
- Recovery gate now supports database dump restore, state backup restore,
  file-journal recovery, stale flag cleanup and original-service startup.
- CLI adds `apply` (embedded public key ring; see below); CLI `verify` remains
  read-only.
- RecoveryControl lock is unified at `backups\restore-control.lock` with the
  OFF-06 restore wrapper; `upgrade-control.lock` remains under `upgrade\`.
- A committed journal is never rolled back: after `committed`, recovery only
  starts services and clears the flag.
- Flag token/pendingAction is journaled before flag creation; both kill
  windows have recovery tests.
- Installed `migrations.json` is required before services stop, even when the
  package has no new migrations. It must match `schema_migrations` including
  filename/size/SHA-256/kind; updates may only append old catalog entries. New
  SQL must be in the signed manifest. Migration journal records catalog hashes.
- `cashier/` payload aborts if `CashRegister.exe` is running, with a second
  check immediately before the file transaction.
- Backup verify re-parses the actual container header for `vendor-x25519`.

## Not implemented yet / later gates

- Signed bootstrapper, full-package builder, installer integration and
  Authenticode production signing.
- Real service/task registration and OFF-08 clean-VM acceptance.
- Production signing custody and production certificate thumbprints.

## Build

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File offline/updater/build.ps1 -Test
```

Outputs are written under ignored `work/offline-off-07-2026-11-01/updater-dist`.
The script does not generate an installer or update package.

## Test package (development only)

`keygen` is intentionally test-only:

```powershell
dotnet run --project offline/updater/src/LishoufuUpdater.PackageTool `
  -- keygen --test-only --out-dir work/offline-off-07-2026-11-01/updater-keys

dotnet run --project offline/updater/src/LishoufuUpdater.PackageTool `
  -- build --source <source-root> --out <package.zip> `
  --keys-dir work/offline-off-07-2026-11-01/updater-keys `
  --base 2026.10.31.1 --target 2026.11.01.1 --sequence 2 `
  --min-updater 1.0.0 --work-dir work/offline-off-07-2026-11-01/updater-build
```

Verification:

```powershell
dotnet run --project offline/updater/src/LishoufuUpdater.Cli `
  -- verify --package <package.zip> --keys <keys>/key-ring.json `
  --work-dir work/offline-off-07-2026-11-01/updater-verify `
  --current-version 2026.10.31.1 --current-sequence 1
```

Phase 2 apply (requires a real installed instance, its backup script, and the
installed vendor recipient/public keys):

```powershell
dotnet run --project offline/updater/src/LishoufuUpdater.Cli `
  -- apply --package <package.zip> `
  --install-root C:\Lishoufu --data-root C:\ProgramData\Lishoufu
```

`apply` uses the embedded D01 public key ring, `server/scripts/backup-instance.ps1`,
`data/config/recovery-recipient.json`, `server/license/public-keys.json`, writes
the raw rollback dump plus object inventory under `data\upgrade\database\`, and
uses `backups\maintenance.flag`. It calls the OFF-06 backup verify path before
creating the flag.

## Tests

```powershell
dotnet test offline/updater/tests/LishoufuUpdater.Tests/LishoufuUpdater.Tests.csproj -c Release
```

Current result: **76 passed, 0 failed** (standard xUnit test adapter);
Phase2Tests 32/0 and CrashRecoveryTests 2/0 were each repeated 10 times.
The suite includes the legacy 26-check harness as one xUnit test, full JCS
vectors, Ed25519 positive/negative, ZIP64/abnormal ZIP, path/junction/reparse/ADS/case
rules, journal child hashes and process-kill durability, file-transaction
create/replace/delete/rollback/process-kill recovery, absolute-path/allowlist
negatives, PackageTool keygen/ACL, migration ordering/checksum conflicts,
database/ACL validation, orchestrator success/backup-failure/migration-failure,
exact extra-object rollback, post-commit no-rollback, full migration catalog,
restore-control lock path, embedded key ring, backup verify, state keyId, and
recovery database/state/flag paths.

The npm oracle cross-check is separate:

```powershell
node offline/updater/tools/jcs-oracle/generate.mjs
node offline/updater/tools/jcs-oracle/verify.mjs
```

`testdata/jcs-vectors.json` is generated from `canonicalize@5.1.0`; the .NET
test compares the canonical bytes for every vector. The crash harness under
`tests/LishoufuUpdater.CrashHarness/` is test-only and is never published by
`build.ps1`.

## Operational risks not yet closed

- No live MySQL/TCP run was performed in this increment; database dump/restore
  and migration execution use contract tests and fakes around the real client.
- Exact object inventory checks names/kinds, not table row content or every
  metadata attribute; live failure-matrix validation remains required.
- No live OFF-06 backup container was produced by the orchestrator test.
- State backup covers `installed.json` and `installation.json`, not every
  ProgramData runtime file.
- Real Windows service stop/start and readiness are not exercised here.
- Kill tests are process-termination tests, not power-loss/filesystem faults.
- A real directory junction is tested; elevated symbolic-link testing remains
  for OFF-08.
- This is not the OFF-07 release gate pass.

## Test-only material

`work/offline-off-07-2026-11-01/test-keys/` contains OFF-07 test-only Ed25519
keys and a self-signed test Authenticode certificate. They are local, ignored by
Git, and must never be used for production. Production signing custody and real
certificate thumbprints remain OFF-08/formal-release gates.
