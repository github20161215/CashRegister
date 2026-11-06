using System.Text.Json;
using System.Text.Json.Serialization;
using Lishoufu.Updater.Core.Model;

namespace Lishoufu.Updater.Core.Database;

public sealed class MigrationCatalogDocument
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; } = 1;

    [JsonPropertyName("schema")]
    public MigrationCatalogEntry? Schema { get; init; }

    [JsonPropertyName("migrations")]
    public List<MigrationCatalogEntry> Migrations { get; init; } = new();
}

public sealed class MigrationCatalogEntry
{
    [JsonPropertyName("path")]
    public string Path { get; init; } = string.Empty;

    [JsonPropertyName("size")]
    public long Size { get; init; }

    [JsonPropertyName("sha256")]
    public string Sha256 { get; init; } = string.Empty;
}

public sealed record DatabaseMigrationCatalogEntry(string Sha256, long Size, string Kind);

/// <summary>
/// Contract between the installed server/migrations/migrations.json catalog
/// and the schema_migrations table. The installed catalog must match the DB;
/// an update catalog may only append migrations, never remove, rewrite or
/// reorder old entries.
/// </summary>
public static class MigrationCatalogContract
{
    private static readonly JsonSerializerOptions JsonOptions = new()
    {
        PropertyNameCaseInsensitive = false,
        UnmappedMemberHandling = JsonUnmappedMemberHandling.Disallow,
        ReadCommentHandling = JsonCommentHandling.Disallow,
        AllowTrailingCommas = false,
    };

    public static MigrationCatalogDocument Load(string path)
    {
        if (!File.Exists(path))
        {
            throw new MigrationException($"migrations catalog is missing: {path}");
        }

        MigrationCatalogDocument? document;
        try
        {
            document = JsonSerializer.Deserialize<MigrationCatalogDocument>(
                File.ReadAllBytes(path),
                JsonOptions);
        }
        catch (JsonException ex)
        {
            throw new MigrationException("migrations catalog is not valid JSON", ex);
        }

        ValidateDocument(document);
        return document!;
    }

    public static IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry> ToDatabaseMap(
        MigrationCatalogDocument document)
    {
        ValidateDocument(document);
        var map = new Dictionary<string, DatabaseMigrationCatalogEntry>(StringComparer.Ordinal);
        if (document.Schema is not null)
        {
            map.Add(document.Schema.Path, new DatabaseMigrationCatalogEntry(
                document.Schema.Sha256,
                document.Schema.Size,
                "schema"));
        }

        foreach (var entry in document.Migrations)
        {
            if (!map.TryAdd(entry.Path, new DatabaseMigrationCatalogEntry(
                    entry.Sha256,
                    entry.Size,
                    "migration")))
            {
                throw new MigrationException($"duplicate migrations catalog path: {entry.Path}");
            }
        }

        return map;
    }

    public static void ValidateDatabaseMatchesInstalled(
        MigrationCatalogDocument installed,
        IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry> databaseCatalog)
    {
        var expected = ToDatabaseMap(installed);
        foreach (var pair in expected)
        {
            if (!databaseCatalog.TryGetValue(pair.Key, out var actual))
            {
                throw new MigrationException($"schema_migrations is missing catalog entry: {pair.Key}");
            }

            if (!string.Equals(actual.Sha256, pair.Value.Sha256, StringComparison.Ordinal)
                || actual.Size != pair.Value.Size
                || !string.Equals(actual.Kind, pair.Value.Kind, StringComparison.Ordinal))
            {
                throw new MigrationException($"schema_migrations catalog mismatch for {pair.Key}");
            }
        }

        foreach (var key in databaseCatalog.Keys)
        {
            if (!expected.ContainsKey(key))
            {
                throw new MigrationException($"schema_migrations has an extra catalog entry: {key}");
            }
        }
    }

    public static void ValidateDatabaseMatchesExpected(
        MigrationCatalogDocument expected,
        IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry> databaseCatalog)
    {
        var expectedMap = ToDatabaseMap(expected);
        if (expectedMap.Count != databaseCatalog.Count)
        {
            throw new MigrationException("schema_migrations catalog count does not match migrations.json");
        }

        foreach (var pair in expectedMap)
        {
            if (!databaseCatalog.TryGetValue(pair.Key, out var actual)
                || !string.Equals(actual.Sha256, pair.Value.Sha256, StringComparison.Ordinal)
                || actual.Size != pair.Value.Size
                || !string.Equals(actual.Kind, pair.Value.Kind, StringComparison.Ordinal))
            {
                throw new MigrationException($"schema_migrations catalog mismatch for {pair.Key}");
            }
        }
    }

    public static MigrationCatalogDocument ValidateAppendOnly(
        MigrationCatalogDocument installed,
        MigrationCatalogDocument update,
        IReadOnlyList<ManifestMigration> newMigrations)
    {
        ValidateDocument(installed);
        ValidateDocument(update);
        if (!EntryEquals(installed.Schema, update.Schema))
        {
            throw new MigrationException("migrations.json schema entry changed");
        }

        if (update.Migrations.Count != installed.Migrations.Count + newMigrations.Count)
        {
            throw new MigrationException(
                "migrations.json must contain the old migration prefix plus exactly the new migrations");
        }

        for (var i = 0; i < installed.Migrations.Count; i++)
        {
            if (!EntryEquals(installed.Migrations[i], update.Migrations[i]))
            {
                throw new MigrationException(
                    $"old migrations catalog entry was removed/reordered/rewritten: {installed.Migrations[i].Path}");
            }
        }

        for (var i = 0; i < newMigrations.Count; i++)
        {
            var expected = newMigrations[i];
            var actual = update.Migrations[installed.Migrations.Count + i];
            var expectedName = System.IO.Path.GetFileName(expected.Path);
            if (!string.Equals(actual.Path, expectedName, StringComparison.Ordinal)
                || actual.Size != expected.Size
                || !string.Equals(actual.Sha256, expected.Sha256, StringComparison.Ordinal))
            {
                throw new MigrationException(
                    $"new migration catalog entry does not match manifest: {expected.Path}");
            }
        }

        return update;
    }

    private static IEnumerable<MigrationCatalogEntry> AllEntries(MigrationCatalogDocument document)
    {
        if (document.Schema is not null)
        {
            yield return document.Schema;
        }

        foreach (var entry in document.Migrations)
        {
            yield return entry;
        }
    }

    private static void ValidateDocument(MigrationCatalogDocument? document)
    {
        if (document is null || document.SchemaVersion != 1)
        {
            throw new MigrationException("unsupported migrations catalog schemaVersion");
        }

        if (document.Schema is null
            || !string.Equals(document.Schema.Path, "schema.sql", StringComparison.Ordinal))
        {
            throw new MigrationException("migrations catalog schema entry must be schema.sql");
        }

        var seen = new HashSet<string>(StringComparer.Ordinal);
        foreach (var entry in AllEntries(document))
        {
            ValidateEntry(entry);
            if (!seen.Add(entry.Path))
            {
                throw new MigrationException($"duplicate migrations catalog path: {entry.Path}");
            }
        }
    }

    private static void ValidateEntry(MigrationCatalogEntry entry)
    {
        if (string.IsNullOrWhiteSpace(entry.Path)
            || entry.Path.Contains('/', StringComparison.Ordinal)
            || entry.Path.Contains('\\', StringComparison.Ordinal)
            || entry.Path is "." or ".."
            || !entry.Path.EndsWith(".sql", StringComparison.OrdinalIgnoreCase)
            || entry.Size < 0
            || entry.Sha256.Length != 64
            || entry.Sha256.Any(c => !(c is >= '0' and <= '9' or >= 'a' and <= 'f'))
            || entry.Path.Any(char.IsControl))
        {
            throw new MigrationException($"invalid migrations catalog entry: {entry.Path}");
        }
    }

    private static bool EntryEquals(MigrationCatalogEntry? left, MigrationCatalogEntry? right)
        => left is not null && right is not null
            && string.Equals(left.Path, right.Path, StringComparison.Ordinal)
            && left.Size == right.Size
            && string.Equals(left.Sha256, right.Sha256, StringComparison.Ordinal);
}
