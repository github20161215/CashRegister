using System.Runtime.Versioning;
using System.ServiceProcess;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Database;
using Lishoufu.Updater.Core.Health;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Recovery;
using Lishoufu.Updater.Core.Services;

namespace Lishoufu.UpgradeRecovery;

internal static class Program
{
    private static int Main(string[] args)
    {
        var console = args.Contains("--console", StringComparer.Ordinal);
        var installRoot = ArgumentValue(args, "--install-root") ?? @"C:\Lishoufu";
        var dataRoot = ArgumentValue(args, "--data-root") ?? @"C:\ProgramData\Lishoufu";

        if (!console)
        {
            if (!OperatingSystem.IsWindows())
            {
                Console.Error.WriteLine("RECOVERY_FAIL Windows service host requires Windows");
                return 2;
            }

            ServiceBase.Run(new RecoveryWindowsService(installRoot, dataRoot));
            return 0;
        }

        try
        {
            RecoveryRunner.Run(installRoot, dataRoot, CancellationToken.None);
            Console.WriteLine("RECOVERY_OK");
            return 0;
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine("RECOVERY_FAIL " + ex.Message);
            return 2;
        }
    }

    private static string? ArgumentValue(string[] args, string name)
    {
        for (var i = 0; i < args.Length; i++)
        {
            if (string.Equals(args[i], name, StringComparison.Ordinal) && i + 1 < args.Length)
            {
                return args[i + 1];
            }
        }

        return null;
    }
}

[SupportedOSPlatform("windows")]
internal sealed class RecoveryWindowsService : ServiceBase
{
    private readonly string _installRoot;
    private readonly string _dataRoot;
    private CancellationTokenSource? _cancellation;

    public RecoveryWindowsService(string installRoot, string dataRoot)
    {
        _installRoot = installRoot;
        _dataRoot = dataRoot;
        ServiceName = ServiceNames.UpgradeRecovery;
        CanStop = true;
        CanShutdown = true;
        AutoLog = false;
    }

    protected override void OnStart(string[] args)
    {
        RequestAdditionalTime(600_000);
        _cancellation = new CancellationTokenSource();
        try
        {
            RecoveryRunner.Run(_installRoot, _dataRoot, _cancellation.Token);
            RecoveryLog.Write(_dataRoot, "recovery gate reached Running");
        }
        catch (Exception ex)
        {
            RecoveryLog.Write(_dataRoot, "recovery gate failed: " + ex);
            throw;
        }
    }

    protected override void OnStop()
    {
        _cancellation?.Cancel();
        RecoveryLog.Write(_dataRoot, "recovery gate stop requested");
    }

    protected override void OnShutdown()
    {
        OnStop();
        base.OnShutdown();
    }
}

internal static class RecoveryRunner
{
    public static void Run(string installRoot, string dataRoot, CancellationToken cancellationToken)
    {
        var install = Path.GetFullPath(installRoot);
        var data = Path.GetFullPath(dataRoot);
        var offlineEnv = OfflineEnv.Load(Path.Combine(data, "config", "offline.env"));
        var database = offlineEnv.Database;
        var mysqlRunner = new MySqlCommandRunner(
            install,
            Path.Combine(data, "data", "runtime"));
        var controller = new WindowsServiceController();
        var databaseSnapshot = new MySqlDatabaseSnapshotService(
            install,
            Path.Combine(data, "data", "runtime"));
        var timeout = TimeSpan.FromSeconds(3);

        async Task DatabaseRecovery(UpgradeJournal top, CancellationToken token)
        {
            if (string.IsNullOrWhiteSpace(top.DatabaseDumpPath)
                || string.IsNullOrWhiteSpace(top.DatabaseDumpSha256)
                || top.DatabaseDumpSize is null
                || string.IsNullOrWhiteSpace(top.DatabaseObjectInventoryPath)
                || string.IsNullOrWhiteSpace(top.DatabaseObjectInventorySha256)
                || top.DatabaseObjectInventorySize is null)
            {
                throw new RecoveryGateException("database recovery metadata is incomplete");
            }

            var dump = Path.GetFullPath(top.DatabaseDumpPath);
            var inventory = Path.GetFullPath(top.DatabaseObjectInventoryPath);
            var databaseRoot = Path.GetFullPath(Path.Combine(data, "upgrade", "database"))
                .TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)
                + Path.DirectorySeparatorChar;
            if (!dump.StartsWith(databaseRoot, StringComparison.OrdinalIgnoreCase)
                || !inventory.StartsWith(databaseRoot, StringComparison.OrdinalIgnoreCase))
            {
                throw new RecoveryGateException("database recovery path is outside upgrade/database");
            }

            await databaseSnapshot.RestoreAsync(
                database,
                new DatabaseDumpResult(
                    dump,
                    top.DatabaseDumpSha256,
                    top.DatabaseDumpSize.Value,
                    inventory,
                    top.DatabaseObjectInventorySha256,
                    top.DatabaseObjectInventorySize.Value),
                TimeSpan.FromMinutes(30),
                token).ConfigureAwait(false);
        }

        async Task Readiness(string serviceName, CancellationToken token)
        {
            switch (serviceName)
            {
                case ServiceNames.Php:
                    await FastCgiHealthProbe.ProbeAsync(install, timeout, token).ConfigureAwait(false);
                    break;
                case ServiceNames.Web:
                    await HttpHealthProbe.ProbeAsync(
                        new Uri("http://127.0.0.1:8081/index.php?r=tblgoods/ping"),
                        requirePong: true,
                        timeout,
                        token).ConfigureAwait(false);
                    break;
                case ServiceNames.Svc:
                    await HttpHealthProbe.ProbeAsync(
                        new Uri("http://127.0.0.1:8082/health"),
                        requirePong: false,
                        timeout,
                        token).ConfigureAwait(false);
                    break;
                case ServiceNames.PrintWorker:
                    await MySqlHealthProbe.ProbePrintWorkerAsync(database, mysqlRunner, timeout, token)
                        .ConfigureAwait(false);
                    break;
                default:
                    throw new RecoveryGateException($"no readiness probe for {serviceName}");
            }
        }

        async Task MySqlReadiness(CancellationToken token)
        {
            if (controller.GetState(ServiceNames.MySql) != LishoufuServiceState.Running)
            {
                throw new RecoveryGateException("LishoufuMySQL is not Running");
            }

            await MySqlHealthProbe.ProbeAsync(database, mysqlRunner, timeout, token).ConfigureAwait(false);
        }

        var gate = new RecoveryGate(
            install,
            data,
            controller,
            Readiness,
            MySqlReadiness,
            TimeSpan.FromSeconds(120),
            DatabaseRecovery);
        var result = gate.RunAsync(cancellationToken).GetAwaiter().GetResult();
        RecoveryLog.Write(data, $"recovery result: {result.Message}; services={string.Join(",", result.ServicesStarted)}");
    }
}

internal static class RecoveryLog
{
    public static void Write(string dataRoot, string message)
    {
        try
        {
            var dir = Path.Combine(dataRoot, "data", "logs", "upgrade");
            Directory.CreateDirectory(dir);
            var path = Path.Combine(dir, "recovery.log");
            File.AppendAllText(
                path,
                DateTimeOffset.Now.ToString("O") + " " +
                message.Replace("\r", " ", StringComparison.Ordinal).Replace("\n", " ", StringComparison.Ordinal) +
                Environment.NewLine,
                new System.Text.UTF8Encoding(false));
        }
        catch
        {
            // Service logging must not hide the recovery result.
        }
    }
}
