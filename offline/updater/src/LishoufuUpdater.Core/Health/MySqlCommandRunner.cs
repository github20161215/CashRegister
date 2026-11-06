using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Platform;

namespace Lishoufu.Updater.Core.Health;

public sealed class MySqlCommandRunner
{
    private readonly string _mysqlExe;
    private readonly string _runtimeDir;

    public MySqlCommandRunner(string installRoot, string runtimeDir)
    {
        _mysqlExe = SystemToolPaths.MySqlClient(installRoot);
        _runtimeDir = Path.GetFullPath(runtimeDir);
    }

    public Task<string> RunFixedQueryAsync(
        DatabaseConnection database,
        MySqlFixedQuery query,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        var sql = query switch
        {
            MySqlFixedQuery.SelectOne => "SELECT 1",
            MySqlFixedQuery.PrintWorkerHeartbeat =>
                "SELECT COUNT(*) FROM tbl_print_worker_heartbeat " +
                "WHERE shop_code='_global_' AND last_beat_at >= DATE_SUB(NOW(), INTERVAL 30 SECOND)",
            _ => throw new HealthProbeException("unsupported fixed MySQL query"),
        };
        return RunQueryAsync(database, sql, timeout, cancellationToken);
    }

    private async Task<string> RunQueryAsync(
        DatabaseConnection database,
        string query,
        TimeSpan timeout,
        CancellationToken cancellationToken)
    {
        if (!File.Exists(_mysqlExe))
        {
            throw new HealthProbeException($"mysql client is missing: {_mysqlExe}");
        }

        try
        {
            using var defaults = MySqlDefaultsFile.Create(database, _runtimeDir);
            var arguments = new List<string>
            {
                "--defaults-extra-file=" + defaults.Path,
                "--protocol=TCP",
                "--connect-timeout=3",
                "--batch",
                "--skip-column-names",
                "--execute=" + query,
            };
            var result = await MySqlProcessRunner.RunAsync(
                _mysqlExe,
                arguments,
                stdinFile: null,
                timeout,
                cancellationToken).ConfigureAwait(false);
            if (result.ExitCode != 0)
            {
                throw new HealthProbeException(
                    $"mysql health query failed with exit code {result.ExitCode}: {result.Stderr.Trim()}");
            }

            return result.Stdout.Trim();
        }
        catch (DatabaseOperationException ex)
        {
            throw new HealthProbeException(ex.Message, ex);
        }
    }
}

public static class MySqlHealthProbe
{
    public static async Task<HealthProbeResult> ProbeAsync(
        DatabaseConnection database,
        MySqlCommandRunner runner,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        var value = await runner.RunFixedQueryAsync(database, MySqlFixedQuery.SelectOne, timeout, cancellationToken).ConfigureAwait(false);
        if (!string.Equals(value, "1", StringComparison.Ordinal))
        {
            throw new HealthProbeException("MySQL SELECT 1 did not return 1");
        }

        return new HealthProbeResult(true, "SELECT 1");
    }

    public static async Task<HealthProbeResult> ProbePrintWorkerAsync(
        DatabaseConnection database,
        MySqlCommandRunner runner,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        var value = await runner.RunFixedQueryAsync(database, MySqlFixedQuery.PrintWorkerHeartbeat, timeout, cancellationToken).ConfigureAwait(false);
        if (!string.Equals(value, "1", StringComparison.Ordinal))
        {
            throw new HealthProbeException("PrintWorker heartbeat is older than 30 seconds");
        }

        return new HealthProbeResult(true, "database heartbeat fresh");
    }
}

public enum MySqlFixedQuery
{
    SelectOne,
    PrintWorkerHeartbeat,
}
