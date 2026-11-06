using System.Text.Json;
using Lishoufu.Updater.Core.Backup;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Database;
using Lishoufu.Updater.Core.Health;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Services;
using Lishoufu.Updater.Core.State;
using Lishoufu.Updater.Core.Upgrade;

namespace Lishoufu.Updater.Cli;

internal static class Program
{
    private const string UpdaterVersion = "1.0.0";

    private static int Main(string[] args)
    {
        try
        {
            if (args.Length == 0 || args[0] is "-h" or "--help" or "help")
            {
                PrintUsage();
                return 0;
            }

            return args[0] switch
            {
                "verify" => Verify(args.Skip(1).ToArray()),
                "apply" => Apply(args.Skip(1).ToArray()),
                _ => Fail($"unknown command: {args[0]}"),
            };
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine("UPDATE_FAIL " + ex.Message);
            return 2;
        }
    }

    private static int Verify(string[] args)
    {
        var options = Parse(args);
        var package = Required(options, "package");
        var keysPath = Required(options, "keys");
        var workDir = Required(options, "work-dir");
        Directory.CreateDirectory(workDir);

        var keyRing = UpdateKeyRing.Load(keysPath);
        InstallationState? state = null;
        options.TryGetValue("data-root", out var dataRoot);
        options.TryGetValue("install-root", out var installRoot);
        if (dataRoot is not null && installRoot is not null)
        {
            state = new InstallationStateStore(dataRoot).Load(installRoot);
        }
        else if (options.TryGetValue("current-version", out var currentVersion)
                 && options.TryGetValue("current-sequence", out var currentSequenceText)
                 && long.TryParse(currentSequenceText, out var currentSequence))
        {
            state = new InstallationState(
                currentVersion,
                currentSequence,
                installRoot ?? Path.GetDirectoryName(package) ?? ".",
                dataRoot ?? Path.GetDirectoryName(package) ?? ".");
        }

        using var verified = PackageVerifier.Verify(
            package,
            keyRing,
            workDir,
            options.TryGetValue("updater-version", out var updaterVersion) ? updaterVersion : UpdaterVersion,
            state);

        var result = new
        {
            ok = true,
            package = verified.PackagePath,
            packageSha256 = verified.PackageSha256,
            manifestSha256 = verified.ManifestSha256,
            manifestKeyId = verified.ManifestKeyId,
            sha256SumsKeyId = verified.Sha256SumsKeyId,
            targetVersion = verified.Manifest.TargetVersion,
            releaseSequence = verified.Manifest.ReleaseSequence,
            payloadFiles = verified.Manifest.Payload.Count,
            migrations = verified.Manifest.Migrations.Count,
            deletions = verified.Manifest.Deletions.Count,
        };
        Console.WriteLine(JsonSerializer.Serialize(result, new JsonSerializerOptions { WriteIndented = true }));
        return 0;
    }

    private static int Apply(string[] args)
    {
        var options = Parse(args);
        var package = Required(options, "package");
        if (options.ContainsKey("keys"))
        {
            throw new ArgumentException("apply uses the embedded key ring; --keys is not accepted");
        }

        var dataRoot = Path.GetFullPath(Required(options, "data-root"));
        var installRoot = Path.GetFullPath(Required(options, "install-root"));
        var workDir = options.TryGetValue("work-dir", out var work)
            ? Path.GetFullPath(work)
            : Path.Combine(dataRoot, "upgrade", "verify");
        Directory.CreateDirectory(workDir);
        var updaterVersion = options.TryGetValue("updater-version", out var updater)
            ? updater
            : UpdaterVersion;
        var runId = options.TryGetValue("run-id", out var suppliedRunId)
            ? suppliedRunId
            : "upgrade-" + DateTime.UtcNow.ToString("yyyyMMddHHmmss") + "-" + Guid.NewGuid().ToString("N")[..8];

        var offlineEnv = OfflineEnv.Load(Path.Combine(dataRoot, "config", "offline.env"));
        var stateStore = new InstallationStateStore(dataRoot);
        var currentState = stateStore.Load(installRoot);
        var keyRing = EmbeddedUpdateKeyRing.Load();
        using var verified = PackageVerifier.Verify(
            package,
            keyRing,
            workDir,
            updaterVersion,
            currentState);

        var scriptsRoot = Path.Combine(installRoot, "server", "scripts");
        var backup = new PowerShellBackupInvoker(
            Path.Combine(scriptsRoot, "backup-instance.ps1"),
            scriptsRoot,
            new[] { "backup-instance.ps1" },
            vendorRecipientFile: Path.Combine(dataRoot, "config", "recovery-recipient.json"),
            vendorPublicKeysFile: Path.Combine(installRoot, "server", "license", "public-keys.json"),
            requirePortableVendor: true);
        var runtimeDir = Path.Combine(dataRoot, "data", "runtime");
        var database = new MySqlDatabaseSnapshotService(installRoot, runtimeDir);
        var migrationExecutor = new MySqlMigrationExecutor(installRoot, runtimeDir);
        var migrations = new MigrationRunner(migrationExecutor, installRoot);
        var controller = new WindowsServiceController();
        var mysqlRunner = new MySqlCommandRunner(installRoot, runtimeDir);
        var timeout = TimeSpan.FromSeconds(3);

        async Task Readiness(string serviceName, CancellationToken token)
        {
            switch (serviceName)
            {
                case ServiceNames.Php:
                    await FastCgiHealthProbe.ProbeAsync(installRoot, timeout, token).ConfigureAwait(false);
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
                    await MySqlHealthProbe.ProbePrintWorkerAsync(
                        offlineEnv.Database,
                        mysqlRunner,
                        timeout,
                        token).ConfigureAwait(false);
                    break;
                default:
                    throw new ServiceControlException($"no readiness probe for {serviceName}");
            }
        }

        var orchestrator = new UpgradeOrchestrator(
            installRoot,
            dataRoot,
            backup,
            database,
            migrations,
            controller,
            Readiness,
            offlineEnv.Database);
        var result = orchestrator.ApplyAsync(verified, currentState, runId).GetAwaiter().GetResult();
        Console.WriteLine(JsonSerializer.Serialize(new
        {
            ok = true,
            runId = result.RunId,
            backupContainer = result.BackupContainerPath,
            databaseDump = result.DatabaseDumpPath,
            servicesStarted = result.ServicesStarted,
        }, new JsonSerializerOptions { WriteIndented = true }));
        return 0;
    }

    private static Dictionary<string, string> Parse(string[] args)
    {
        var result = new Dictionary<string, string>(StringComparer.Ordinal);
        for (var i = 0; i < args.Length; i++)
        {
            var arg = args[i];
            if (!arg.StartsWith("--", StringComparison.Ordinal))
            {
                throw new ArgumentException($"unexpected argument: {arg}");
            }

            var name = arg[2..];
            if (i + 1 >= args.Length || args[i + 1].StartsWith("--", StringComparison.Ordinal))
            {
                result[name] = "true";
                continue;
            }

            result[name] = args[++i];
        }

        return result;
    }

    private static string Required(IReadOnlyDictionary<string, string> options, string name)
    {
        if (!options.TryGetValue(name, out var value) || string.IsNullOrWhiteSpace(value))
        {
            throw new ArgumentException($"missing --{name}");
        }

        return value;
    }

    private static int Fail(string message)
    {
        Console.Error.WriteLine("UPDATE_FAIL " + message);
        return 2;
    }

    private static void PrintUsage()
    {
        Console.WriteLine(
            "LishoufuUpdater verify --package <zip> --keys <keyring.json> --work-dir <dir> " +
            "[--data-root <dir> --install-root <dir> | --current-version <v> --current-sequence <n>] " +
            "[--updater-version 1.0.0]\n" +
            "LishoufuUpdater apply --package <zip> " +
            "--data-root <dir> --install-root <dir> [--work-dir <dir>] " +
            "[--run-id <safe-id>] [--updater-version 1.0.0]");
    }
}
