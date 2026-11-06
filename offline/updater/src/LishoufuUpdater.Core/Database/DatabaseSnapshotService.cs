using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Health;
using Lishoufu.Updater.Core.Platform;

namespace Lishoufu.Updater.Core.Database;

public enum DatabaseObjectKind
{
    Table,
    View,
    Procedure,
    Function,
    Trigger,
    Event,
}

[JsonConverter(typeof(JsonStringEnumConverter))]
public sealed record DatabaseObject(DatabaseObjectKind Kind, string Name);

public sealed class DatabaseObjectInventory
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; } = 1;

    [JsonPropertyName("database")]
    public string Database { get; init; } = string.Empty;

    [JsonPropertyName("objects")]
    public List<DatabaseObject> Objects { get; init; } = new();
}

public sealed record DatabaseDumpResult(
    string Path,
    string Sha256,
    long Size,
    string InventoryPath,
    string InventorySha256,
    long InventorySize);

public interface IDatabaseSnapshotService
{
    Task<DatabaseDumpResult> DumpAsync(
        DatabaseConnection database,
        string outputPath,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);

    Task RestoreAsync(
        DatabaseConnection database,
        DatabaseDumpResult dump,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);
}

/// <summary>
/// Raw database snapshot used by the upgrade transaction. This is deliberately
/// separate from the encrypted OFF-06 backup container: the raw dump and its
/// object inventory are same-machine rollback images in the ACL-protected
/// upgrade/data directory.
/// </summary>
public sealed class MySqlDatabaseSnapshotService : IDatabaseSnapshotService
{
    private static readonly JsonSerializerOptions InventoryJson = new()
    {
        WriteIndented = true,
        Converters = { new JsonStringEnumConverter() },
    };

    private readonly string _mysqlDump;
    private readonly string _mysql;
    private readonly string _runtimeDir;

    public MySqlDatabaseSnapshotService(string installRoot, string runtimeDir)
    {
        _mysqlDump = SystemToolPaths.MySqlDump(installRoot);
        _mysql = SystemToolPaths.MySqlClient(installRoot);
        _runtimeDir = Path.GetFullPath(runtimeDir);
    }

    public async Task<DatabaseDumpResult> DumpAsync(
        DatabaseConnection database,
        string outputPath,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        ValidateDatabaseName(database.Database);
        var output = Path.GetFullPath(outputPath);
        var inventoryPath = output + ".objects.json";
        Directory.CreateDirectory(Path.GetDirectoryName(output) ?? ".");
        if (File.Exists(output) || File.Exists(inventoryPath))
        {
            throw new DatabaseOperationException($"database dump/inventory already exists: {output}");
        }

        var temp = output + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            var inventory = await CaptureInventoryAsync(database, timeout, cancellationToken)
                .ConfigureAwait(false);
            var inventoryResult = await WriteInventoryAsync(
                inventory,
                inventoryPath,
                cancellationToken).ConfigureAwait(false);

            using var defaults = MySqlDefaultsFile.Create(database, _runtimeDir);
            var arguments = new List<string>
            {
                "--defaults-extra-file=" + defaults.Path,
                "--single-transaction",
                "--routines",
                "--triggers",
                "--events",
                "--default-character-set=utf8mb4",
                "--set-gtid-purged=OFF",
                "--no-tablespaces",
                "--result-file=" + temp,
                database.Database,
            };
            var result = await MySqlProcessRunner.RunAsync(
                _mysqlDump,
                arguments,
                stdinFile: null,
                timeout,
                cancellationToken).ConfigureAwait(false);
            if (result.ExitCode != 0)
            {
                throw new DatabaseOperationException(
                    $"mysqldump failed with exit code {result.ExitCode}: {result.Stderr.Trim()}");
            }

            var info = new FileInfo(temp);
            if (!info.Exists || info.Length == 0)
            {
                throw new DatabaseOperationException("mysqldump produced an empty file");
            }

            WindowsAcl.RestrictToSystemAndAdministrators(temp);
            var sha256 = ComputeFileSha256(temp);
            File.Move(temp, output, overwrite: false);
            return new DatabaseDumpResult(
                output,
                sha256,
                info.Length,
                inventoryResult.Path,
                inventoryResult.Sha256,
                inventoryResult.Size);
        }
        catch
        {
            TryDelete(output);
            TryDelete(inventoryPath);
            throw;
        }
        finally
        {
            TryDelete(temp);
        }
    }

    public async Task RestoreAsync(
        DatabaseConnection database,
        DatabaseDumpResult dump,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        ValidateDatabaseName(database.Database);
        VerifyFile(dump.Path, dump.Size, dump.Sha256, "database dump");
        VerifyFile(dump.InventoryPath, dump.InventorySize, dump.InventorySha256, "database object inventory");
        var before = LoadInventory(dump.InventoryPath, database.Database);
        var current = await CaptureInventoryAsync(database, timeout, cancellationToken).ConfigureAwait(false);

        var conflicts = DatabaseObjectRollback.FindTypeConflicts(before, current);
        var preScript = DatabaseObjectRollback.BuildDropScript(conflicts, database.Database);
        if (preScript.Length > 0)
        {
            await ExecuteSqlAsync(database, preScript, timeout, cancellationToken).ConfigureAwait(false);
        }

        using (var defaults = MySqlDefaultsFile.Create(database, _runtimeDir))
        {
            var arguments = new List<string>
            {
                "--defaults-extra-file=" + defaults.Path,
                "--default-character-set=utf8mb4",
                database.Database,
            };
            var result = await MySqlProcessRunner.RunAsync(
                _mysql,
                arguments,
                dump.Path,
                timeout,
                cancellationToken).ConfigureAwait(false);
            if (result.ExitCode != 0)
            {
                throw new DatabaseOperationException(
                    $"mysql restore failed with exit code {result.ExitCode}: {result.Stderr.Trim()}");
            }
        }

        var afterRestore = await CaptureInventoryAsync(database, timeout, cancellationToken).ConfigureAwait(false);
        var extras = DatabaseObjectRollback.FindExtras(before, afterRestore);
        var postScript = DatabaseObjectRollback.BuildDropScript(extras, database.Database);
        if (postScript.Length > 0)
        {
            await ExecuteSqlAsync(database, postScript, timeout, cancellationToken).ConfigureAwait(false);
        }

        var final = await CaptureInventoryAsync(database, timeout, cancellationToken).ConfigureAwait(false);
        if (!InventoryEquals(before, final))
        {
            throw new DatabaseOperationException(
                "database object inventory does not match the pre-upgrade snapshot after restore");
        }
    }

    public async Task<DatabaseObjectInventory> CaptureInventoryAsync(
        DatabaseConnection database,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        ValidateDatabaseName(database.Database);
        var encoded = Convert.ToBase64String(Encoding.UTF8.GetBytes(database.Database));
        var query =
            "SELECT 'table',HEX(TABLE_NAME) FROM information_schema.TABLES " +
            $"WHERE TABLE_SCHEMA=CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) AND TABLE_TYPE='BASE TABLE' " +
            "UNION ALL SELECT 'view',HEX(TABLE_NAME) FROM information_schema.TABLES " +
            $"WHERE TABLE_SCHEMA=CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) AND TABLE_TYPE='VIEW' " +
            "UNION ALL SELECT 'procedure',HEX(ROUTINE_NAME) FROM information_schema.ROUTINES " +
            $"WHERE ROUTINE_SCHEMA=CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) AND ROUTINE_TYPE='PROCEDURE' " +
            "UNION ALL SELECT 'function',HEX(ROUTINE_NAME) FROM information_schema.ROUTINES " +
            $"WHERE ROUTINE_SCHEMA=CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) AND ROUTINE_TYPE='FUNCTION' " +
            "UNION ALL SELECT 'trigger',HEX(TRIGGER_NAME) FROM information_schema.TRIGGERS " +
            $"WHERE TRIGGER_SCHEMA=CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) " +
            "UNION ALL SELECT 'event',HEX(EVENT_NAME) FROM information_schema.EVENTS " +
            $"WHERE EVENT_SCHEMA=CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) " +
            "ORDER BY 1,2";
        var output = await ExecuteSqlAsync(database, query, timeout, cancellationToken).ConfigureAwait(false);
        var objects = new List<DatabaseObject>();
        foreach (var rawLine in output.Split('\n'))
        {
            var line = rawLine.TrimEnd('\r');
            if (line.Length == 0)
            {
                continue;
            }

            var fields = line.Split('\t');
            if (fields.Length != 2 || fields[1].Length % 2 != 0
                || !TryParseKind(fields[0], out var kind))
            {
                throw new DatabaseOperationException("unexpected database object inventory result");
            }

            var name = Encoding.UTF8.GetString(Convert.FromHexString(fields[1]));
            if (name.Length == 0)
            {
                throw new DatabaseOperationException("empty database object name");
            }

            objects.Add(new DatabaseObject(kind, name));
        }

        return new DatabaseObjectInventory
        {
            SchemaVersion = 1,
            Database = database.Database,
            Objects = objects,
        };
    }

    public static void ValidateDatabaseName(string database)
    {
        if (string.IsNullOrWhiteSpace(database)
            || database.Length > 64
            || database.Any(c => !(char.IsAsciiLetterOrDigit(c) || c == '_')))
        {
            throw new DatabaseOperationException("unsafe MySQL database name");
        }
    }

    private async Task<(string Path, string Sha256, long Size)> WriteInventoryAsync(
        DatabaseObjectInventory inventory,
        string path,
        CancellationToken cancellationToken)
    {
        var fullPath = Path.GetFullPath(path);
        Directory.CreateDirectory(Path.GetDirectoryName(fullPath) ?? ".");
        if (File.Exists(fullPath))
        {
            throw new DatabaseOperationException($"database object inventory already exists: {fullPath}");
        }

        var temp = fullPath + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            var bytes = JsonSerializer.SerializeToUtf8Bytes(inventory, InventoryJson);
            await File.WriteAllBytesAsync(temp, bytes, cancellationToken).ConfigureAwait(false);
            WindowsAcl.RestrictToSystemAndAdministrators(temp);
            var info = new FileInfo(temp);
            var sha256 = ComputeFileSha256(temp);
            File.Move(temp, fullPath, overwrite: false);
            return (fullPath, sha256, info.Length);
        }
        finally
        {
            TryDelete(temp);
        }
    }

    private static DatabaseObjectInventory LoadInventory(string path, string database)
    {
        DatabaseObjectInventory? inventory;
        try
        {
            inventory = JsonSerializer.Deserialize<DatabaseObjectInventory>(
                File.ReadAllBytes(path),
                InventoryJson);
        }
        catch (JsonException ex)
        {
            throw new DatabaseOperationException("database object inventory is not valid JSON", ex);
        }

        if (inventory is null || inventory.SchemaVersion != 1
            || !string.Equals(inventory.Database, database, StringComparison.Ordinal)
            || inventory.Objects.Any(o => string.IsNullOrWhiteSpace(o.Name))
            || inventory.Objects.Distinct().Count() != inventory.Objects.Count)
        {
            throw new DatabaseOperationException("database object inventory is invalid");
        }

        return inventory;
    }

    private async Task<string> ExecuteSqlAsync(
        DatabaseConnection database,
        string sql,
        TimeSpan timeout,
        CancellationToken cancellationToken)
    {
        using var defaults = MySqlDefaultsFile.Create(database, _runtimeDir);
        var arguments = new List<string>
        {
            "--defaults-extra-file=" + defaults.Path,
            "--protocol=TCP",
            "--connect-timeout=3",
            "--batch",
            "--skip-column-names",
            "--default-character-set=utf8mb4",
            "--execute=" + sql,
            database.Database,
        };
        var result = await MySqlProcessRunner.RunAsync(
            _mysql,
            arguments,
            stdinFile: null,
            timeout,
            cancellationToken).ConfigureAwait(false);
        if (result.ExitCode != 0)
        {
            throw new DatabaseOperationException(
                $"mysql object inventory/cleanup failed with exit code {result.ExitCode}: {result.Stderr.Trim()}");
        }

        return result.Stdout;
    }

    private static bool TryParseKind(string value, out DatabaseObjectKind kind)
    {
        switch (value)
        {
            case "table":
                kind = DatabaseObjectKind.Table;
                return true;
            case "view":
                kind = DatabaseObjectKind.View;
                return true;
            case "procedure":
                kind = DatabaseObjectKind.Procedure;
                return true;
            case "function":
                kind = DatabaseObjectKind.Function;
                return true;
            case "trigger":
                kind = DatabaseObjectKind.Trigger;
                return true;
            case "event":
                kind = DatabaseObjectKind.Event;
                return true;
            default:
                kind = default;
                return false;
        }
    }

    private static bool InventoryEquals(DatabaseObjectInventory left, DatabaseObjectInventory right)
    {
        var leftSet = left.Objects.ToHashSet();
        var rightSet = right.Objects.ToHashSet();
        return leftSet.SetEquals(rightSet);
    }

    private static void VerifyFile(string path, long expectedSize, string expectedSha256, string label)
    {
        if (!File.Exists(path))
        {
            throw new DatabaseOperationException($"{label} is missing: {path}");
        }

        var info = new FileInfo(path);
        if (info.Length != expectedSize
            || !string.Equals(ComputeFileSha256(path), expectedSha256, StringComparison.Ordinal))
        {
            throw new DatabaseOperationException($"{label} size/SHA-256 mismatch");
        }
    }

    private static string ComputeFileSha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    private static void TryDelete(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }
        }
        catch
        {
            // Best-effort temp cleanup.
        }
    }
}

public static class DatabaseObjectRollback
{
    /// <summary>
    /// Builds a fixed-template drop script for objects that are not in the
    /// pre-upgrade inventory. Object names come from information_schema and are
    /// quoted; no caller SQL is accepted.
    /// </summary>
    public static IReadOnlyList<DatabaseObject> FindTypeConflicts(
        DatabaseObjectInventory before,
        DatabaseObjectInventory current)
    {
        var beforeKinds = before.Objects
            .GroupBy(o => o.Name, StringComparer.Ordinal)
            .ToDictionary(g => g.Key, g => g.Select(o => o.Kind).ToList(), StringComparer.Ordinal);
        return current.Objects
            .Where(o => beforeKinds.TryGetValue(o.Name, out var kinds) && !kinds.Contains(o.Kind))
            .ToList();
    }

    public static IReadOnlyList<DatabaseObject> FindExtras(
        DatabaseObjectInventory before,
        DatabaseObjectInventory current)
    {
        var known = before.Objects.ToHashSet();
        return current.Objects.Where(o => !known.Contains(o)).ToList();
    }

    public static string BuildDropScript(IEnumerable<DatabaseObject> objects, string database)
    {
        ValidateDatabase(database);
        var ordered = objects
            .Distinct()
            .OrderBy(o => Rank(o.Kind))
            .ThenBy(o => o.Name, StringComparer.Ordinal)
            .ToList();
        if (ordered.Count == 0)
        {
            return string.Empty;
        }

        var builder = new StringBuilder();
        builder.AppendLine("SET FOREIGN_KEY_CHECKS=0;");
        foreach (var obj in ordered)
        {
            var name = Quote(database) + "." + Quote(obj.Name);
            var statement = obj.Kind switch
            {
                DatabaseObjectKind.Table => "DROP TABLE IF EXISTS " + name + ";",
                DatabaseObjectKind.View => "DROP VIEW IF EXISTS " + name + ";",
                DatabaseObjectKind.Procedure => "DROP PROCEDURE IF EXISTS " + name + ";",
                DatabaseObjectKind.Function => "DROP FUNCTION IF EXISTS " + name + ";",
                DatabaseObjectKind.Trigger => "DROP TRIGGER IF EXISTS " + name + ";",
                DatabaseObjectKind.Event => "DROP EVENT IF EXISTS " + name + ";",
                _ => throw new DatabaseOperationException("unsupported database object kind"),
            };
            builder.AppendLine(statement);
        }

        builder.AppendLine("SET FOREIGN_KEY_CHECKS=1;");
        return builder.ToString();
    }

    private static int Rank(DatabaseObjectKind kind) => kind switch
    {
        DatabaseObjectKind.Trigger => 0,
        DatabaseObjectKind.Event => 1,
        DatabaseObjectKind.Procedure => 2,
        DatabaseObjectKind.Function => 3,
        DatabaseObjectKind.View => 4,
        DatabaseObjectKind.Table => 5,
        _ => 6,
    };

    private static string Quote(string value) => "`" + value.Replace("`", "``", StringComparison.Ordinal) + "`";

    private static void ValidateDatabase(string database)
    {
        if (string.IsNullOrWhiteSpace(database)
            || database.Length > 64
            || database.Any(c => !(char.IsAsciiLetterOrDigit(c) || c == '_')))
        {
            throw new DatabaseOperationException("unsafe MySQL database name");
        }
    }
}
