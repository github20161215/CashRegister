using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.State;
using Lishoufu.Updater.Core.Validation;

namespace Lishoufu.Updater.Core.Journal;

public sealed class JournalStore
{
    private static readonly JsonSerializerOptions JsonOptions = new()
    {
        WriteIndented = true,
        PropertyNameCaseInsensitive = false,
        UnmappedMemberHandling = System.Text.Json.Serialization.JsonUnmappedMemberHandling.Disallow,
        ReadCommentHandling = JsonCommentHandling.Disallow,
        AllowTrailingCommas = false,
    };

    private static readonly UTF8Encoding Utf8NoBom = new(false, true);

    public JournalStore(string dataRoot)
    {
        var upgradeRoot = Path.Combine(Path.GetFullPath(dataRoot), "upgrade");
        UpgradeRoot = upgradeRoot;
        TopPath = Path.Combine(upgradeRoot, "upgrade.journal.json");
        TopPrevPath = Path.Combine(upgradeRoot, "upgrade.journal.json.prev");
        FilesPath = Path.Combine(upgradeRoot, "upgrade.files.journal.json");
        FilesPrevPath = Path.Combine(upgradeRoot, "upgrade.files.journal.json.prev");
        MigrationsPath = Path.Combine(upgradeRoot, "upgrade.migrations.journal.json");
        MigrationsPrevPath = Path.Combine(upgradeRoot, "upgrade.migrations.journal.json.prev");
    }

    public string UpgradeRoot { get; }

    public string TopPath { get; }

    public string TopPrevPath { get; }

    public string FilesPath { get; }

    public string FilesPrevPath { get; }

    public string MigrationsPath { get; }

    public string MigrationsPrevPath { get; }

    public bool Exists => File.Exists(TopPath);

    public void DeleteTerminal()
    {
        if (!Exists)
        {
            return;
        }

        var top = ReadTop();
        var terminal = string.Equals(top.Phase, "rolled-back", StringComparison.Ordinal)
            || string.Equals(top.Phase, "recovered", StringComparison.Ordinal)
            || string.Equals(top.Phase, "completed", StringComparison.Ordinal);
        if (!terminal)
        {
            throw new JournalException($"journal is not terminal: {top.Phase}");
        }

        foreach (var path in new[]
                 {
                     TopPrevPath, FilesPrevPath, MigrationsPrevPath, TopPath, FilesPath, MigrationsPath,
                 })
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }
        }
    }

    public void WriteInitial(UpgradeJournal top, FileJournal files, MigrationJournal migrations)
    {
        ValidateRunId(top.RunId, files.RunId, migrations.RunId);
        Directory.CreateDirectory(UpgradeRoot);
        if (File.Exists(TopPath))
        {
            throw new JournalException("top journal already exists");
        }

        WriteFilesInternal(files, initial: true);
        WriteMigrationsInternal(migrations, initial: true);
        WriteNewTop(top);
    }

    public void WriteTop(UpgradeJournal top)
    {
        ValidateRunId(top.RunId);
        FillChildHashes(top);
        var bytes = Serialize(top, PackageLimits.MaxTopJournalBytes);
        AtomicFile.WriteReplace(TopPath, bytes, TopPrevPath);
    }

    public void WriteFiles(FileJournal files, bool initial = false)
    {
        ValidateRunId(files.RunId);
        WriteFilesInternal(files, initial);
    }

    public void WriteMigrations(MigrationJournal migrations, bool initial = false)
    {
        ValidateRunId(migrations.RunId);
        WriteMigrationsInternal(migrations, initial);
    }

    public UpgradeJournal ReadTop()
    {
        EnsureFile(TopPath, PackageLimits.MaxTopJournalBytes);
        var journal = JsonSerializer.Deserialize<UpgradeJournal>(File.ReadAllBytes(TopPath), JsonOptions)
            ?? throw new JournalException("top journal is empty");
        if (journal.SchemaVersion != 1 || journal.PhaseSeq < 0
            || !string.Equals(journal.FilesJournal, "upgrade.files.journal.json", StringComparison.Ordinal)
            || !string.Equals(journal.MigrationsJournal, "upgrade.migrations.journal.json", StringComparison.Ordinal))
        {
            throw new JournalException("top journal schema/reference is invalid");
        }

        ValidateRunId(journal.RunId);
        VerifyChildHash(journal.FilesJournalSha256, FilesPath, "file");
        VerifyChildHash(journal.MigrationsJournalSha256, MigrationsPath, "migration");
        return journal;
    }

    public FileJournal ReadFiles()
    {
        EnsureFile(FilesPath, PackageLimits.MaxFileJournalBytes);
        var journal = JsonSerializer.Deserialize<FileJournal>(File.ReadAllBytes(FilesPath), JsonOptions)
            ?? throw new JournalException("file journal is empty");
        if (journal.SchemaVersion != 1 || journal.PhaseSeq < 0)
        {
            throw new JournalException("file journal schema is invalid");
        }

        ValidateRunId(journal.RunId);
        return journal;
    }

    public MigrationJournal ReadMigrations()
    {
        EnsureFile(MigrationsPath, PackageLimits.MaxMigrationJournalBytes);
        var journal = JsonSerializer.Deserialize<MigrationJournal>(File.ReadAllBytes(MigrationsPath), JsonOptions)
            ?? throw new JournalException("migration journal is empty");
        if (journal.SchemaVersion != 1 || journal.PhaseSeq < 0)
        {
            throw new JournalException("migration journal schema is invalid");
        }

        ValidateRunId(journal.RunId);
        return journal;
    }

    private void WriteNewTop(UpgradeJournal top)
    {
        FillChildHashes(top);
        var bytes = Serialize(top, PackageLimits.MaxTopJournalBytes);
        AtomicFile.WriteNew(TopPath, bytes);
    }

    private void FillChildHashes(UpgradeJournal top)
    {
        if (File.Exists(FilesPath))
        {
            top.FilesJournalSha256 = ComputeFileSha256(FilesPath);
        }

        if (File.Exists(MigrationsPath))
        {
            top.MigrationsJournalSha256 = ComputeFileSha256(MigrationsPath);
        }
    }

    private static void VerifyChildHash(string? expected, string path, string label)
    {
        if (string.IsNullOrEmpty(expected))
        {
            return;
        }

        if (!File.Exists(path))
        {
            throw new JournalException($"{label} journal is missing");
        }

        var actual = ComputeFileSha256(path);
        if (!string.Equals(expected, actual, StringComparison.OrdinalIgnoreCase))
        {
            throw new JournalException($"{label} journal SHA-256 mismatch");
        }
    }

    private static string ComputeFileSha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    private void WriteFilesInternal(FileJournal files, bool initial)
    {
        var bytes = Serialize(files, PackageLimits.MaxFileJournalBytes);
        if (initial)
        {
            AtomicFile.WriteNew(FilesPath, bytes);
        }
        else
        {
            AtomicFile.WriteReplace(FilesPath, bytes, FilesPrevPath);
        }
    }

    private void WriteMigrationsInternal(MigrationJournal migrations, bool initial)
    {
        var bytes = Serialize(migrations, PackageLimits.MaxMigrationJournalBytes);
        if (initial)
        {
            AtomicFile.WriteNew(MigrationsPath, bytes);
        }
        else
        {
            AtomicFile.WriteReplace(MigrationsPath, bytes, MigrationsPrevPath);
        }
    }

    private static byte[] Serialize<T>(T value, long maxBytes)
    {
        var bytes = Utf8NoBom.GetBytes(JsonSerializer.Serialize(value, JsonOptions));
        if (bytes.Length > maxBytes)
        {
            throw new JournalException($"journal exceeds {maxBytes} bytes");
        }

        return bytes;
    }

    private static void EnsureFile(string path, long maxBytes)
    {
        if (!File.Exists(path))
        {
            throw new JournalException($"journal is missing: {Path.GetFileName(path)}");
        }

        if (new FileInfo(path).Length > maxBytes)
        {
            throw new JournalException($"journal exceeds limit: {Path.GetFileName(path)}");
        }
    }

    private static void ValidateRunId(params string[] runIds)
    {
        if (runIds.Length == 0 || runIds.Any(string.IsNullOrWhiteSpace))
        {
            throw new JournalException("journal runId is missing");
        }

        if (runIds.Distinct(StringComparer.Ordinal).Count() != 1)
        {
            throw new JournalException("journal runId mismatch");
        }

        foreach (var runId in runIds)
        {
            if (runId.Any(c => !(char.IsAsciiLetterOrDigit(c) || c is '-' or '_')))
            {
                throw new JournalException("journal runId contains unsafe characters");
            }
        }
    }
}

public sealed class JournalException : Exception
{
    public JournalException(string message)
        : base(message)
    {
    }
}
