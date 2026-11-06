using Lishoufu.Updater.Core.Backup;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Database;
using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Locks;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Services;
using Lishoufu.Updater.Core.State;

namespace Lishoufu.Updater.Core.Upgrade;

public sealed record UpgradeResult(
    string RunId,
    string BackupContainerPath,
    string DatabaseDumpPath,
    IReadOnlyList<string> ServicesStarted);

public sealed class UpgradeOrchestrator
{
    private readonly string _installRoot;
    private readonly string _dataRoot;
    private readonly IBackupInvoker _backup;
    private readonly IDatabaseSnapshotService _database;
    private readonly IMigrationRunner _migrations;
    private readonly IServiceController _services;
    private readonly Func<string, CancellationToken, Task> _readiness;
    private readonly DatabaseConnection _databaseConnection;
    private readonly TimeSpan _lockTimeout;
    private readonly TimeSpan _backupTimeout;
    private readonly TimeSpan _databaseTimeout;
    private readonly TimeSpan _migrationTimeout;
    private readonly TimeSpan _serviceInterval;
    private readonly TimeSpan _serviceTimeout;
    private readonly ICashierProcessProbe _cashierProcessProbe;

    public UpgradeOrchestrator(
        string installRoot,
        string dataRoot,
        IBackupInvoker backup,
        IDatabaseSnapshotService database,
        IMigrationRunner migrations,
        IServiceController services,
        Func<string, CancellationToken, Task> readiness,
        DatabaseConnection databaseConnection,
        TimeSpan? lockTimeout = null,
        TimeSpan? backupTimeout = null,
        TimeSpan? databaseTimeout = null,
        TimeSpan? migrationTimeout = null,
        TimeSpan? serviceInterval = null,
        TimeSpan? serviceTimeout = null,
        ICashierProcessProbe? cashierProcessProbe = null)
    {
        _installRoot = Path.GetFullPath(installRoot);
        _dataRoot = Path.GetFullPath(dataRoot);
        _backup = backup;
        _database = database;
        _migrations = migrations;
        _services = services;
        _readiness = readiness;
        _databaseConnection = databaseConnection;
        _lockTimeout = lockTimeout ?? TimeSpan.FromSeconds(120);
        _backupTimeout = backupTimeout ?? TimeSpan.FromMinutes(30);
        _databaseTimeout = databaseTimeout ?? TimeSpan.FromMinutes(30);
        _migrationTimeout = migrationTimeout ?? TimeSpan.FromMinutes(30);
        _serviceInterval = serviceInterval ?? TimeSpan.FromSeconds(2);
        _serviceTimeout = serviceTimeout ?? TimeSpan.FromSeconds(120);
        _cashierProcessProbe = cashierProcessProbe ?? new WindowsCashierProcessProbe();
    }

    public async Task<UpgradeResult> ApplyAsync(
        VerifiedPackage package,
        InstallationState currentState,
        string runId,
        CancellationToken cancellationToken = default)
    {
        ValidateRunId(runId);
        EnsureCashierClosedIfNeeded(package);
        var journals = new JournalStore(_dataRoot);
        using var locks = UpgradeControlLocks.Acquire(
            Path.Combine(_dataRoot, "upgrade"),
            Path.Combine(_dataRoot, "backups"),
            _lockTimeout,
            cancellationToken);
        var flagPath = Path.Combine(_dataRoot, "backups", "maintenance.flag");
        if (journals.Exists)
        {
            var existing = journals.ReadTop();
            var terminal = string.Equals(existing.Phase, "rolled-back", StringComparison.Ordinal)
                || string.Equals(existing.Phase, "recovered", StringComparison.Ordinal)
                || string.Equals(existing.Phase, "completed", StringComparison.Ordinal);
            if (!terminal || File.Exists(flagPath))
            {
                throw new UpgradeException("an upgrade journal already exists; run recovery before retrying");
            }

            journals.DeleteTerminal();
        }

        _migrations.Preflight(package);

        var servicesBefore = ServiceNames.BusinessStartOrder
            .Where(name => _services.GetState(name) == LishoufuServiceState.Running)
            .ToList();
        var top = new UpgradeJournal
        {
            RunId = runId,
            PhaseSeq = 1,
            Phase = "starting",
            PendingAction = "stop-services",
            ServicesBefore = servicesBefore,
            FromVersion = currentState.ProductVersion,
            FromReleaseSequence = currentState.ReleaseSequence,
            ToVersion = package.Manifest.TargetVersion,
            ToReleaseSequence = package.Manifest.ReleaseSequence,
        };
        journals.WriteInitial(
            top,
            new FileJournal { RunId = runId, PhaseSeq = 1 },
            new MigrationJournal { RunId = runId, PhaseSeq = 1 });

        var stateStore = new InstallationStateStore(_dataRoot);
        var installedBefore = TryRead(stateStore.InstalledPath);
        var mirrorBefore = TryRead(stateStore.InstallationPath);
        var stateBackupDir = Path.Combine(_dataRoot, "upgrade", "state", runId);
        var token = Guid.NewGuid().ToString("N");
        var backupPath = Path.Combine(_dataRoot, "backups", "upgrade-" + runId + ".lsfbak");
        var databaseDir = Path.Combine(_dataRoot, "upgrade", "database");
        var databaseDumpPath = Path.Combine(databaseDir, runId + ".sql");
        var flagCreated = false;
        var databaseDumpCreated = false;
        var fileTransactionStarted = false;
        var stateTouched = false;
        var committed = false;
        FileTransaction? fileTransaction = null;

        try
        {
            var stopResult = new ServiceOrchestrator(
                _services,
                _serviceInterval,
                _serviceTimeout).StopBusinessServices(cancellationToken);
            top.ServicesBefore = stopResult.OriginallyRunning.ToList();
            top.Phase = "services-stopped";
            top.PendingAction = "backup";
            top.PhaseSeq++;
            journals.WriteTop(top);

            var backup = await _backup.RunAsync(
                _installRoot,
                _dataRoot,
                backupPath,
                _backupTimeout,
                cancellationToken).ConfigureAwait(false);
            var verifiedBackup = await _backup.VerifyAsync(
                _installRoot,
                _dataRoot,
                backup.ContainerPath,
                _backupTimeout,
                cancellationToken).ConfigureAwait(false);
            if (!verifiedBackup.Verified || !verifiedBackup.DatabaseDumpPresent
                || verifiedBackup.ContainerRecipientTypes is null
                || !verifiedBackup.ContainerRecipientTypes.Contains("vendor-x25519", StringComparer.Ordinal))
            {
                throw new BackupInvocationException(
                    "backup verification did not confirm a portable vendor recipient and database dump");
            }

            top.BackupRunId = runId;
            top.BackupContainerPath = backup.ContainerPath;
            top.BackupContainerSha256 = backup.ContainerSha256;
            top.BackupVerified = true;
            top.BackupPayloadSha256 = verifiedBackup.PayloadSha256;
            top.Phase = "backed-up";
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);

            // Persist ownership before creating the flag. A kill can leave
            // either (journal has token, flag missing) or (flag exists,
            // journal still says flag-pending); both are recoverable.
            top.MaintenanceToken = token;
            top.Phase = "flag-pending";
            top.PendingAction = "maintenance-flag";
            top.PhaseSeq++;
            journals.WriteTop(top);

            MaintenanceFlag.Create(flagPath, runId, token);
            flagCreated = true;
            top.Phase = "flag-created";
            top.PendingAction = "database-dump";
            top.PhaseSeq++;
            journals.WriteTop(top);

            Directory.CreateDirectory(databaseDir);
            var dump = await _database.DumpAsync(
                _databaseConnection,
                databaseDumpPath,
                _databaseTimeout,
                cancellationToken).ConfigureAwait(false);
            databaseDumpCreated = true;
            top.DatabaseDumpPath = dump.Path;
            top.DatabaseDumpSha256 = dump.Sha256;
            top.DatabaseDumpSize = dump.Size;
            top.DatabaseObjectInventoryPath = dump.InventoryPath;
            top.DatabaseObjectInventorySha256 = dump.InventorySha256;
            top.DatabaseObjectInventorySize = dump.InventorySize;
            top.Phase = "database-dumped";
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);

            await _migrations.ApplyAsync(
                package,
                _databaseConnection,
                journals,
                top,
                _migrationTimeout,
                cancellationToken).ConfigureAwait(false);

            // Re-check immediately before touching cashier files; the first
            // check is before services stop, but the operator may start
            // CashRegister.exe during backup/dump/migration.
            EnsureCashierClosedIfNeeded(package);
            fileTransaction = new FileTransaction(
                _installRoot,
                _dataRoot,
                runId,
                journals);
            top.Phase = "files";
            top.PendingAction = "files";
            top.PhaseSeq++;
            journals.WriteTop(top);
            fileTransactionStarted = true;
            fileTransaction.Apply(package, top);

            stateTouched = true;
            WriteStateBackup(stateBackupDir, installedBefore, mirrorBefore);
            top.Phase = "state";
            top.PendingAction = "state";
            top.PhaseSeq++;
            journals.WriteTop(top);
            stateStore.Save(
                new InstallationState(
                    package.Manifest.TargetVersion,
                    package.Manifest.ReleaseSequence,
                    _installRoot,
                    _dataRoot),
                package.PackageSha256,
                package.ManifestSha256,
                package.ManifestKeyId,
                package.Sha256SumsKeyId);
            top.Phase = "state-saved";
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);

            top.Phase = "starting-services";
            top.PendingAction = "services";
            top.PhaseSeq++;
            journals.WriteTop(top);
            new ServiceOrchestrator(
                _services,
                _serviceInterval,
                _serviceTimeout).StartBusinessServices(
                top.ServicesBefore,
                _readiness,
                cancellationToken);
            top.Phase = "services-ready";
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);

            // After this point the database, files and state are committed.
            // Recovery must not roll them back; it may only finish service
            // startup and maintenance-flag cleanup.
            top.Phase = "committed";
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);
            committed = true;

            // Mark the commit durable before removing the maintenance flag.
            // A crash between these two steps is handled by RecoveryGate,
            // which clears the stale flag without rolling back the upgrade.
            top.Phase = "completed";
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);
            MaintenanceFlag.DeleteIfToken(flagPath, token);
            flagCreated = false;
            top.MaintenanceToken = null;
            TryDeleteDirectory(stateBackupDir);
            top.PhaseSeq++;
            journals.WriteTop(top);
            return new UpgradeResult(
                runId,
                top.BackupContainerPath ?? backupPath,
                top.DatabaseDumpPath ?? databaseDumpPath,
                top.ServicesBefore);
        }
        catch (Exception ex)
        {
            if (committed)
            {
                top.Phase = "commit-cleanup-failed";
                top.PendingAction = "commit-cleanup";
                top.PhaseSeq++;
                top.MaintenanceToken = flagCreated ? token : null;
                try
                {
                    journals.WriteTop(top);
                }
                catch
                {
                    // The committed journal is already durable; preserve the
                    // original failure instead of attempting a rollback.
                }

                throw new UpgradeException(
                    "upgrade committed; post-commit cleanup requires recovery",
                    ex);
            }

            var rollbackErrors = new List<Exception>();
            if (databaseDumpCreated && top.DatabaseDumpPath is not null
                && top.DatabaseDumpSha256 is not null && top.DatabaseDumpSize is not null
                && top.DatabaseObjectInventoryPath is not null
                && top.DatabaseObjectInventorySha256 is not null
                && top.DatabaseObjectInventorySize is not null)
            {
                try
                {
                    await _database.RestoreAsync(
                        _databaseConnection,
                        new DatabaseDumpResult(
                            top.DatabaseDumpPath,
                            top.DatabaseDumpSha256,
                            top.DatabaseDumpSize.Value,
                            top.DatabaseObjectInventoryPath,
                            top.DatabaseObjectInventorySha256,
                            top.DatabaseObjectInventorySize.Value),
                        _databaseTimeout,
                        CancellationToken.None).ConfigureAwait(false);
                }
                catch (Exception rollbackEx)
                {
                    rollbackErrors.Add(rollbackEx);
                }
            }

            if (fileTransactionStarted && fileTransaction is not null)
            {
                try
                {
                    fileTransaction.Recover(top);
                }
                catch (Exception rollbackEx)
                {
                    rollbackErrors.Add(rollbackEx);
                }
            }

            if (stateTouched)
            {
                try
                {
                    RestoreStateFile(stateStore.InstalledPath, installedBefore);
                    RestoreStateFile(stateStore.InstallationPath, mirrorBefore);
                    TryDeleteDirectory(stateBackupDir);
                }
                catch (Exception rollbackEx)
                {
                    rollbackErrors.Add(rollbackEx);
                }
            }

            if (flagCreated && rollbackErrors.Count == 0)
            {
                try
                {
                    MaintenanceFlag.DeleteIfToken(flagPath, token);
                    flagCreated = false;
                }
                catch (Exception rollbackEx)
                {
                    rollbackErrors.Add(rollbackEx);
                }
            }

            var servicesStarted = new List<string>();
            if (rollbackErrors.Count == 0)
            {
                try
                {
                    new ServiceOrchestrator(
                        _services,
                        _serviceInterval,
                        _serviceTimeout).StartBusinessServices(
                        top.ServicesBefore,
                        _readiness,
                        CancellationToken.None);
                    servicesStarted.AddRange(top.ServicesBefore);
                }
                catch (Exception rollbackEx)
                {
                    rollbackErrors.Add(rollbackEx);
                }
            }

            top.Phase = rollbackErrors.Count == 0 ? "rolled-back" : "rollback-failed";
            top.PendingAction = rollbackErrors.Count == 0 ? "none" : "manual-recovery";
            top.PhaseSeq++;
            top.MaintenanceToken = flagCreated ? token : null;
            try
            {
                journals.WriteTop(top);
            }
            catch (Exception journalEx)
            {
                rollbackErrors.Add(journalEx);
            }

            if (rollbackErrors.Count > 0)
            {
                throw new UpgradeException(
                    "upgrade failed and rollback did not complete",
                    new AggregateException(new[] { ex }.Concat(rollbackErrors)));
            }

            throw new UpgradeException(
                "upgrade failed; rollback completed",
                ex);
        }
    }

    private static byte[]? TryRead(string path)
        => File.Exists(path) ? File.ReadAllBytes(path) : null;

    private static void WriteStateBackup(string directory, byte[]? installed, byte[]? mirror)
    {
        Directory.CreateDirectory(directory);
        if (installed is not null)
        {
            AtomicFile.WriteAtomic(Path.Combine(directory, "installed.json"), installed);
        }

        if (mirror is not null)
        {
            AtomicFile.WriteAtomic(Path.Combine(directory, "installation.json"), mirror);
        }
    }

    private static void TryDeleteDirectory(string path)
    {
        try
        {
            if (Directory.Exists(path))
            {
                Directory.Delete(path, recursive: true);
            }
        }
        catch
        {
            // Cleanup must not hide the upgrade result.
        }
    }

    private static void RestoreStateFile(string path, byte[]? bytes)
    {
        if (bytes is null)
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }

            return;
        }

        AtomicFile.WriteAtomic(path, bytes);
    }

    private void EnsureCashierClosedIfNeeded(VerifiedPackage package)
    {
        var touchesCashier = package.Manifest.Payload.Any(file =>
                file.Path.StartsWith("cashier/", StringComparison.OrdinalIgnoreCase))
            || package.Manifest.Deletions.Any(file =>
                file.Path.StartsWith("cashier/", StringComparison.OrdinalIgnoreCase));
        if (!touchesCashier)
        {
            return;
        }

        var running = _cashierProcessProbe.GetRunningCashRegisterProcesses();
        if (running.Count > 0)
        {
            throw new UpgradeException(
                "CashRegister.exe is running; close the cashier application before upgrading cashier files");
        }
    }

    private static void ValidateRunId(string runId)
    {
        if (string.IsNullOrWhiteSpace(runId) || runId.Length > 128
            || runId.Any(c => !(char.IsAsciiLetterOrDigit(c) || c is '-' or '_')))
        {
            throw new UpgradeException("runId contains unsafe characters");
        }
    }
}

public sealed class UpgradeException : Exception
{
    public UpgradeException(string message)
        : base(message)
    {
    }

    public UpgradeException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
