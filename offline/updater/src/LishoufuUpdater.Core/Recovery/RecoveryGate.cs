using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Locks;
using Lishoufu.Updater.Core.Services;
using Lishoufu.Updater.Core.State;

namespace Lishoufu.Updater.Core.Recovery;

public sealed class RecoveryGate
{
    private readonly string _installRoot;
    private readonly string _dataRoot;
    private readonly IServiceController _services;
    private readonly Func<string, CancellationToken, Task> _readinessCheck;
    private readonly Func<CancellationToken, Task>? _mysqlReadiness;
    private readonly TimeSpan _lockTimeout;
    private readonly Func<UpgradeJournal, CancellationToken, Task>? _databaseRecovery;

    public RecoveryGate(
        string installRoot,
        string dataRoot,
        IServiceController services,
        Func<string, CancellationToken, Task> readinessCheck,
        Func<CancellationToken, Task>? mysqlReadiness = null,
        TimeSpan? lockTimeout = null,
        Func<UpgradeJournal, CancellationToken, Task>? databaseRecovery = null)
    {
        _installRoot = Path.GetFullPath(installRoot);
        _dataRoot = Path.GetFullPath(dataRoot);
        _services = services;
        _readinessCheck = readinessCheck;
        _mysqlReadiness = mysqlReadiness;
        _lockTimeout = lockTimeout ?? TimeSpan.FromSeconds(120);
        _databaseRecovery = databaseRecovery;
    }

    public async Task<RecoveryResult> RunAsync(CancellationToken cancellationToken = default)
    {
        var journals = new JournalStore(_dataRoot);
        using var locks = UpgradeControlLocks.Acquire(
            Path.Combine(_dataRoot, "upgrade"),
            Path.Combine(_dataRoot, "backups"),
            _lockTimeout,
            cancellationToken);

        if (!journals.Exists)
        {
            var services = await StartServicesAsync(
                Array.Empty<string>(),
                fallbackToExisting: true,
                cancellationToken).ConfigureAwait(false);
            return new RecoveryResult(
                false,
                services,
                services.Count == 0 ? "no journal" : "no journal; started services");
        }

        var top = journals.ReadTop();
        if (string.Equals(top.Phase, "rollback-failed", StringComparison.Ordinal)
            || string.Equals(top.PendingAction, "manual-recovery", StringComparison.Ordinal))
        {
            throw new RecoveryGateException("previous rollback failed; manual recovery is required");
        }

        if (string.Equals(top.Phase, "completed", StringComparison.Ordinal)
            || string.Equals(top.Phase, "committed", StringComparison.Ordinal)
            || string.Equals(top.Phase, "commit-cleanup-failed", StringComparison.Ordinal))
        {
            var completedFlag = Path.Combine(_dataRoot, "backups", "maintenance.flag");
            if (File.Exists(completedFlag))
            {
                if (string.IsNullOrEmpty(top.MaintenanceToken))
                {
                    throw new RecoveryGateException("completed journal has a flag but no token");
                }

                MaintenanceFlag.DeleteIfToken(completedFlag, top.MaintenanceToken);
            }

            var services = await StartServicesAsync(
                top.ServicesBefore,
                fallbackToExisting: true,
                cancellationToken).ConfigureAwait(false);
            top.Phase = "completed";
            top.PendingAction = "none";
            top.MaintenanceToken = null;
            top.PhaseSeq++;
            journals.WriteTop(top);
            return new RecoveryResult(false, services, "completed");
        }

        if (string.Equals(top.Phase, "rolled-back", StringComparison.Ordinal)
            || string.Equals(top.Phase, "recovered", StringComparison.Ordinal))
        {
            return new RecoveryResult(false, top.ServicesBefore, "no recoverable pending action");
        }

        // A crash can leave some business services running or half-stopped.
        // Stop them before touching the database or files.
        new ServiceOrchestrator(_services).StopBusinessServices(cancellationToken);

        var dumpPending = string.Equals(top.PendingAction, "database-dump", StringComparison.OrdinalIgnoreCase);
        var pendingDatabase = top.PendingAction.StartsWith("migration", StringComparison.OrdinalIgnoreCase)
            || (!dumpPending && top.PendingAction.StartsWith("database", StringComparison.OrdinalIgnoreCase))
            || (!dumpPending && top.PendingAction.StartsWith("db", StringComparison.OrdinalIgnoreCase));
        if (pendingDatabase && _databaseRecovery is null)
        {
            throw new RecoveryGateException(
                $"database recovery is not configured for pendingAction {top.PendingAction}");
        }

        if (top.DatabaseDumpPath is not null)
        {
            if (_databaseRecovery is null)
            {
                throw new RecoveryGateException("database dump recovery is not configured");
            }

            await _databaseRecovery(top, cancellationToken).ConfigureAwait(false);
        }
        else if (pendingDatabase)
        {
            throw new RecoveryGateException(
                $"database recovery has no dump path for pendingAction {top.PendingAction}");
        }

        var stateBackupDir = Path.Combine(_dataRoot, "upgrade", "state", top.RunId);
        if (Directory.Exists(stateBackupDir))
        {
            var stateStore = new InstallationStateStore(_dataRoot);
            RestoreIfExists(stateStore.InstalledPath, Path.Combine(stateBackupDir, "installed.json"));
            RestoreIfExists(stateStore.InstallationPath, Path.Combine(stateBackupDir, "installation.json"));
        }

        var didFileRecovery = false;
        var filesPath = journals.FilesPath;
        if (File.Exists(filesPath))
        {
            var files = journals.ReadFiles();
            if (files.Entries.Count > 0)
            {
                var fileTransaction = new FileTransaction(
                    _installRoot,
                    _dataRoot,
                    top.RunId,
                    journals);
                fileTransaction.Recover(top);
                didFileRecovery = true;
            }
        }

        var flagPath = Path.Combine(_dataRoot, "backups", "maintenance.flag");
        if (File.Exists(flagPath))
        {
            if (string.IsNullOrEmpty(top.MaintenanceToken))
            {
                throw new RecoveryGateException("maintenance.flag exists but the journal has no token");
            }

            MaintenanceFlag.DeleteIfToken(flagPath, top.MaintenanceToken);
        }

        var startedServices = await StartServicesAsync(
            top.ServicesBefore,
            fallbackToExisting: false,
            cancellationToken).ConfigureAwait(false);

        top.Phase = didFileRecovery ? "rolled-back" : "recovered";
        top.PendingAction = "none";
        top.MaintenanceToken = null;
        top.PhaseSeq++;
        top.UpdatedAt = DateTimeOffset.Now.ToString("O");
        journals.WriteTop(top);

        return new RecoveryResult(true, startedServices, "recovered and started services");
    }

    private async Task<IReadOnlyList<string>> StartServicesAsync(
        IReadOnlyCollection<string> desired,
        bool fallbackToExisting,
        CancellationToken cancellationToken)
    {
        var services = desired.Count > 0
            ? desired.ToList()
            : fallbackToExisting
                ? ServiceNames.BusinessStartOrder
                    .Where(name => _services.GetState(name) != LishoufuServiceState.Missing)
                    .ToList()
                : new List<string>();
        if (services.Count == 0)
        {
            return services;
        }

        if (_mysqlReadiness is not null)
        {
            await _mysqlReadiness(cancellationToken).ConfigureAwait(false);
        }

        new ServiceOrchestrator(_services).StartBusinessServices(
            services,
            _readinessCheck,
            cancellationToken);
        return services;
    }

    private static void RestoreIfExists(string target, string backup)
    {
        if (File.Exists(backup))
        {
            AtomicFile.WriteAtomic(target, File.ReadAllBytes(backup));
        }
    }
}

public sealed record RecoveryResult(bool Recovered, IReadOnlyList<string> ServicesStarted, string Message);

public sealed class RecoveryGateException : Exception
{
    public RecoveryGateException(string message)
        : base(message)
    {
    }

    public RecoveryGateException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
