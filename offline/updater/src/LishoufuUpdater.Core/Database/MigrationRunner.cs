using System.Security.Cryptography;
using System.Text;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Health;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Platform;
using Lishoufu.Updater.Core.Validation;

namespace Lishoufu.Updater.Core.Database;

public sealed record ExistingMigration(string Sha256, long Size, string Kind);

public interface IMySqlMigrationExecutor
{
    Task<IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry>> GetCatalogAsync(
        DatabaseConnection database,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);

    Task<ExistingMigration?> GetExistingAsync(
        DatabaseConnection database,
        string filename,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);

    /// <summary>
    /// Read-only schema probe used after migrations: returns whether the given
    /// column exists in the current database.
    /// </summary>
    Task<bool> HasColumnAsync(
        DatabaseConnection database,
        string table,
        string column,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);

    Task ApplyAsync(
        DatabaseConnection database,
        string filePath,
        string filename,
        string sha256,
        long size,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);
}

public interface IMigrationRunner
{
    void Preflight(VerifiedPackage package);

    Task<MigrationRunResult> ApplyAsync(
        VerifiedPackage package,
        DatabaseConnection database,
        JournalStore journals,
        UpgradeJournal top,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);
}

public sealed record MigrationRunResult(int Applied, int Skipped);

public sealed class MigrationRunner : IMigrationRunner
{
    private readonly IMySqlMigrationExecutor _executor;
    private readonly string _installRoot;

    public MigrationRunner(IMySqlMigrationExecutor executor, string installRoot)
    {
        _executor = executor;
        _installRoot = Path.GetFullPath(installRoot);
    }

    public void Preflight(VerifiedPackage package)
    {
        var installedPath = Path.Combine(
            _installRoot,
            "server",
            "migrations",
            "migrations.json");
        var installed = MigrationCatalogContract.Load(installedPath);
        var packageCatalogPath = Path.Combine(
            Path.GetFullPath(package.ExtractedDirectory),
            "payload",
            "server",
            "migrations",
            "migrations.json");
        if (File.Exists(packageCatalogPath))
        {
            var update = MigrationCatalogContract.Load(packageCatalogPath);
            MigrationCatalogContract.ValidateAppendOnly(
                installed,
                update,
                package.Manifest.Migrations);
        }
        else if (package.Manifest.Migrations.Count > 0)
        {
            throw new MigrationException("update package is missing migrations.json");
        }
    }

    public async Task<MigrationRunResult> ApplyAsync(
        VerifiedPackage package,
        DatabaseConnection database,
        JournalStore journals,
        UpgradeJournal top,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        if (!string.Equals(top.RunId, journals.ReadTop().RunId, StringComparison.Ordinal))
        {
            throw new MigrationException("migration runId mismatch");
        }

        var sourceRoot = Path.GetFullPath(package.ExtractedDirectory);
        var newEntries = new List<MigrationEntry>();
        var appliedEntries = new List<MigrationEntry>();
        var catalog = new Dictionary<string, DatabaseMigrationCatalogEntry>(
            await _executor.GetCatalogAsync(database, timeout, cancellationToken).ConfigureAwait(false),
            StringComparer.Ordinal);
        var installedCatalogPath = Path.Combine(
            _installRoot,
            "server",
            "migrations",
            "migrations.json");
        var installedCatalog = MigrationCatalogContract.Load(installedCatalogPath);
        MigrationCatalogContract.ValidateDatabaseMatchesInstalled(installedCatalog, catalog);

        var packageCatalogPath = Path.Combine(
            sourceRoot,
            "payload",
            "server",
            "migrations",
            "migrations.json");
        MigrationCatalogDocument? expectedCatalog = installedCatalog;
        string newCatalogSha256;
        if (File.Exists(packageCatalogPath))
        {
            var updateCatalog = MigrationCatalogContract.Load(packageCatalogPath);
            expectedCatalog = MigrationCatalogContract.ValidateAppendOnly(
                installedCatalog,
                updateCatalog,
                package.Manifest.Migrations);
            newCatalogSha256 = ComputeFileSha256(packageCatalogPath);
        }
        else if (package.Manifest.Migrations.Count > 0)
        {
            throw new MigrationException("update package is missing migrations.json");
        }
        else
        {
            newCatalogSha256 = ComputeFileSha256(installedCatalogPath);
        }

        var currentCatalogSha256 = ComputeFileSha256(installedCatalogPath);
        var seq = 0;
        foreach (var migration in package.Manifest.Migrations)
        {
            cancellationToken.ThrowIfCancellationRequested();
            seq++;
            PathPolicy.ValidateTargetPath(migration.Path);
            if (migration.Path.Length > 191)
            {
                throw new MigrationException($"migration filename is too long: {migration.Path}");
            }

            var source = ResolveMigrationSource(sourceRoot, migration.Path);
            VerifyMigrationFile(source, migration.Size, migration.Sha256);
            var existing = Candidates(migration.Path)
                .Where(catalog.ContainsKey)
                .Select(candidate => catalog[candidate].Sha256)
                .ToList();
            if (existing.Count > 0)
            {
                var conflict = existing.FirstOrDefault(value =>
                    !string.Equals(value, migration.Sha256, StringComparison.Ordinal));
                if (conflict is not null)
                {
                    throw new MigrationException(
                        $"schema_migrations checksum conflict for {migration.Path}: " +
                        $"existing={conflict}, package={migration.Sha256}");
                }

                appliedEntries.Add(new MigrationEntry
                {
                    Seq = seq,
                    Path = migration.Path,
                    Size = migration.Size,
                    Sha256 = migration.Sha256,
                    State = "applied",
                });
                continue;
            }

            newEntries.Add(new MigrationEntry
            {
                Seq = seq,
                Path = migration.Path,
                Size = migration.Size,
                Sha256 = migration.Sha256,
                State = "planned",
            });
        }

        var journal = new MigrationJournal
        {
            RunId = top.RunId,
            PhaseSeq = top.PhaseSeq,
            New = newEntries,
            Applied = appliedEntries,
            CurrentCatalogSha256 = currentCatalogSha256,
            NewCatalogSha256 = newCatalogSha256,
            State = "running",
        };
        journals.WriteMigrations(journal);
        top.Phase = "migrations";
        top.PendingAction = "migrations:prepare";
        top.PhaseSeq++;
        journals.WriteTop(top);

        foreach (var entry in newEntries)
        {
            cancellationToken.ThrowIfCancellationRequested();
            var source = ResolveMigrationSource(sourceRoot, entry.Path);
            VerifyMigrationFile(source, entry.Size, entry.Sha256);

            entry.State = "pending";
            journal.PhaseSeq = top.PhaseSeq;
            journals.WriteMigrations(journal);
            top.PendingAction = $"migration:{entry.Seq}";
            top.Phase = "migrations";
            top.PhaseSeq++;
            journals.WriteTop(top);

            try
            {
                await _executor.ApplyAsync(
                    database,
                    source,
                    entry.Path,
                    entry.Sha256,
                    entry.Size,
                    timeout,
                    cancellationToken).ConfigureAwait(false);
            }
            catch (Exception ex)
            {
                entry.State = "failed";
                journal.PhaseSeq = top.PhaseSeq;
                journals.WriteMigrations(journal);
                top.Phase = "migration-failed";
                top.PendingAction = $"migration:{entry.Seq}";
                top.PhaseSeq++;
                journals.WriteTop(top);
                throw new MigrationException(
                    $"migration failed: {entry.Path}: {ex.Message}",
                    ex);
            }

            entry.State = "applied";
            catalog[MySqlMigrationExecutor.DatabaseFilename(entry.Path)] = new DatabaseMigrationCatalogEntry(entry.Sha256, entry.Size, "migration");
            journal.PhaseSeq = top.PhaseSeq;
            journals.WriteMigrations(journal);
            top.PendingAction = "none";
            top.PhaseSeq++;
            journals.WriteTop(top);
        }

        var finalCatalog = await _executor.GetCatalogAsync(database, timeout, cancellationToken).ConfigureAwait(false);
        foreach (var migration in package.Manifest.Migrations)
        {
            var values = Candidates(migration.Path)
                .Where(finalCatalog.ContainsKey)
                .Select(candidate => finalCatalog[candidate].Sha256)
                .ToList();
            if (values.Count == 0
                || values.Any(value => !string.Equals(value, migration.Sha256, StringComparison.Ordinal)))
            {
                throw new MigrationException(
                    $"schema_migrations catalog does not contain the expected checksum: {migration.Path}");
            }
        }

        if (expectedCatalog is not null)
        {
            MigrationCatalogContract.ValidateDatabaseMatchesExpected(expectedCatalog, finalCatalog);
        }

        // P1（2026-11-17）：升级包必须真正把首次登录强制改密列迁移出来。只读校验，
        // 缺列时明确失败并阻止升级完成（而不是等到 boss-login 运行时报 500）。
        if (!await _executor.HasColumnAsync(
                database,
                "tbl_cashiers",
                "must_change_password",
                timeout,
                cancellationToken).ConfigureAwait(false))
        {
            throw new MigrationException(
                "required schema missing: tbl_cashiers.must_change_password; " +
                "apply migration 20261031_03_cashier_must_change_password.sql");
        }

        journal.State = "applied";
        journal.PhaseSeq = top.PhaseSeq;
        journals.WriteMigrations(journal);
        top.Phase = "migrations-done";
        top.PendingAction = "none";
        top.PhaseSeq++;
        journals.WriteTop(top);
        return new MigrationRunResult(newEntries.Count, appliedEntries.Count);
    }

    private static string ComputeFileSha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(stream))
            .ToLowerInvariant();
    }

    private static IEnumerable<string> Candidates(string manifestPath)
    {
        var basename = MySqlMigrationExecutor.DatabaseFilename(manifestPath);
        yield return basename;
        if (!string.Equals(basename, manifestPath, StringComparison.Ordinal))
        {
            yield return manifestPath;
        }
    }

    private static string ResolveMigrationSource(string extractedRoot, string targetPath)
    {
        var relative = PathPolicy.ToPackagePath(targetPath);
        var source = Path.GetFullPath(
            Path.Combine(extractedRoot, relative.Replace('/', Path.DirectorySeparatorChar)));
        var root = extractedRoot.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)
            + Path.DirectorySeparatorChar;
        if (!source.StartsWith(root, StringComparison.OrdinalIgnoreCase))
        {
            throw new MigrationException($"migration source escapes extract root: {targetPath}");
        }

        return source;
    }

    private static void VerifyMigrationFile(string source, long expectedSize, string expectedSha256)
    {
        var info = new FileInfo(source);
        if (!info.Exists || info.Length != expectedSize)
        {
            throw new MigrationException($"migration size mismatch: {source}");
        }

        using var stream = File.OpenRead(source);
        var actual = Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
        if (!string.Equals(actual, expectedSha256, StringComparison.Ordinal))
        {
            throw new MigrationException($"migration SHA-256 mismatch: {source}");
        }
    }
}

public sealed class MySqlMigrationExecutor : IMySqlMigrationExecutor
{
    private const string EnsureTableSql =
        "CREATE TABLE IF NOT EXISTS schema_migrations (" +
        "filename varchar(191) NOT NULL, sha256 char(64) NOT NULL DEFAULT '', " +
        "size bigint unsigned NOT NULL DEFAULT 0, kind varchar(16) NOT NULL DEFAULT 'migration', " +
        "applied_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (filename)" +
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci";

    private readonly string _mysqlExe;
    private readonly string _runtimeDir;

    public MySqlMigrationExecutor(string installRoot, string runtimeDir)
    {
        _mysqlExe = SystemToolPaths.MySqlClient(installRoot);
        _runtimeDir = Path.GetFullPath(runtimeDir);
    }

    public async Task<IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry>> GetCatalogAsync(
        DatabaseConnection database,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        MySqlDatabaseSnapshotService.ValidateDatabaseName(database.Database);
        await ExecuteSqlAsync(database, EnsureTableSql, timeout, cancellationToken).ConfigureAwait(false);
        var output = await ExecuteSqlAsync(
            database,
            "SELECT HEX(filename),sha256,size,kind FROM schema_migrations ORDER BY filename",
            timeout,
            cancellationToken).ConfigureAwait(false);
        var catalog = new Dictionary<string, DatabaseMigrationCatalogEntry>(StringComparer.Ordinal);
        foreach (var rawLine in output.Split((char)10))
        {
            var line = rawLine.TrimEnd((char)13);
            if (line.Length == 0)
            {
                continue;
            }

            var fields = line.Split((char)9);
            if (fields.Length != 4 || fields[0].Length % 2 != 0
                || !long.TryParse(fields[2], out var size))
            {
                throw new MigrationException("unexpected schema_migrations catalog result");
            }

            var filename = Encoding.UTF8.GetString(Convert.FromHexString(fields[0]));
            if (filename.Length == 0
                || !catalog.TryAdd(filename, new DatabaseMigrationCatalogEntry(fields[1], size, fields[3])))
            {
                throw new MigrationException("duplicate or empty schema_migrations filename");
            }
        }

        return catalog;
    }

    public async Task<ExistingMigration?> GetExistingAsync(
        DatabaseConnection database,
        string filename,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        MySqlDatabaseSnapshotService.ValidateDatabaseName(database.Database);
        ValidateFilename(filename);
        await ExecuteSqlAsync(database, EnsureTableSql, timeout, cancellationToken).ConfigureAwait(false);
        var encoded = Convert.ToBase64String(Encoding.UTF8.GetBytes(filename));
        var query =
            "SELECT sha256,size,kind FROM schema_migrations WHERE filename=" +
            $"CONVERT(FROM_BASE64('{encoded}') USING utf8mb4) LIMIT 1";
        var output = await ExecuteSqlAsync(database, query, timeout, cancellationToken).ConfigureAwait(false);
        var line = output.Trim();
        if (line.Length == 0)
        {
            return null;
        }

            var fields = line.Split((char)9);
        if (fields.Length != 3 || !long.TryParse(fields[1], out var size))
        {
            throw new MigrationException("unexpected schema_migrations query result");
        }

        return new ExistingMigration(fields[0], size, fields[2]);
    }

    public async Task<bool> HasColumnAsync(
        DatabaseConnection database,
        string table,
        string column,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        MySqlDatabaseSnapshotService.ValidateDatabaseName(database.Database);
        if (!IsSafeIdentifier(table) || !IsSafeIdentifier(column))
        {
            throw new MigrationException("invalid schema probe table or column name");
        }

        var query =
            "SELECT COUNT(*) FROM information_schema.COLUMNS " +
            $"WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{table}' " +
            $"AND COLUMN_NAME = '{column}'";
        var output = await ExecuteSqlAsync(database, query, timeout, cancellationToken).ConfigureAwait(false);
        return int.TryParse(output.Trim(), out var count) && count > 0;
    }

    private static bool IsSafeIdentifier(string value)
        => value.Length > 0 && value.Length <= 64
           && value.All(c => c is >= 'a' and <= 'z' or >= 'A' and <= 'Z' or >= '0' and <= '9' or '_');

    public async Task ApplyAsync(
        DatabaseConnection database,
        string filePath,
        string filename,
        string sha256,
        long size,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        MySqlDatabaseSnapshotService.ValidateDatabaseName(database.Database);
        ValidateFilename(filename);
        if (size < 0 || sha256.Length != 64 || sha256.Any(c => !(c is >= '0' and <= '9' or >= 'a' and <= 'f')))
        {
            throw new MigrationException("invalid migration size or SHA-256");
        }

        var source = Path.GetFullPath(filePath);
        var info = new FileInfo(source);
        if (!info.Exists || info.Length != size)
        {
            throw new MigrationException($"migration size mismatch: {filename}");
        }

        using (var stream = File.OpenRead(source))
        {
            var actual = Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
            if (!string.Equals(actual, sha256, StringComparison.Ordinal))
            {
                throw new MigrationException($"migration SHA-256 mismatch: {filename}");
            }
        }

        await ExecuteSqlAsync(database, EnsureTableSql, timeout, cancellationToken).ConfigureAwait(false);
        using (var defaults = MySqlDefaultsFile.Create(database, _runtimeDir))
        {
            var arguments = new List<string>
            {
                "--defaults-extra-file=" + defaults.Path,
                "--protocol=TCP",
                "--connect-timeout=3",
                "--default-character-set=utf8mb4",
                database.Database,
            };
            var result = await MySqlProcessRunner.RunAsync(
                _mysqlExe,
                arguments,
                source,
                timeout,
                cancellationToken).ConfigureAwait(false);
            if (result.ExitCode != 0)
            {
                throw new MigrationException(
                    $"mysql migration failed with exit code {result.ExitCode}: {result.Stderr.Trim()}");
            }
        }

        var databaseFilename = Path.GetFileName(filename);
        var encoded = Convert.ToBase64String(Encoding.UTF8.GetBytes(databaseFilename));
        var insert =
            "INSERT INTO schema_migrations(filename,sha256,size,kind) VALUES(" +
            $"CONVERT(FROM_BASE64('{encoded}') USING utf8mb4),'{sha256}',{size},'migration')";
        await ExecuteSqlAsync(database, insert, timeout, cancellationToken).ConfigureAwait(false);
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
            _mysqlExe,
            arguments,
            stdinFile: null,
            timeout,
            cancellationToken).ConfigureAwait(false);
        if (result.ExitCode != 0)
        {
            throw new MigrationException(
                $"mysql metadata query failed with exit code {result.ExitCode}: {result.Stderr.Trim()}");
        }

        return result.Stdout;
    }

    public static string DatabaseFilename(string manifestPath)
        => Path.GetFileName(manifestPath);

    private static IEnumerable<string> DatabaseFilenameCandidates(string manifestPath)
    {
        var basename = DatabaseFilename(manifestPath);
        yield return basename;
        if (!string.Equals(basename, manifestPath, StringComparison.Ordinal))
        {
            yield return manifestPath;
        }
    }

    private static void ValidateFilename(string filename)
    {
        if (string.IsNullOrWhiteSpace(filename) || filename.Length > 191
            || filename.Contains('\n') || filename.Contains('\r') || filename.Contains('\0'))
        {
            throw new MigrationException("invalid migration filename");
        }
    }
}

public sealed class MigrationException : Exception
{
    public MigrationException(string message)
        : base(message)
    {
    }

    public MigrationException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
