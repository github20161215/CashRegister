using System.Text.RegularExpressions;
using Lishoufu.Updater.Core.Model;

namespace Lishoufu.Updater.Core.Validation;

public static partial class ManifestValidator
{
    public const string Product = "lishoufu-offline";
    public const string Platform = "win10-x64";
    private static readonly HashSet<string> AllowedKinds = new(StringComparer.Ordinal)
    {
        "executable", "script", "sql", "config", "asset",
    };

    [GeneratedRegex("^[0-9a-f]{64}$", RegexOptions.CultureInvariant)]
    private static partial Regex LowerHexSha256();

    public static void Validate(UpdateManifest manifest)
    {
        if (manifest.SchemaVersion != 1)
        {
            throw new ManifestValidationException($"unsupported schemaVersion {manifest.SchemaVersion}");
        }

        if (!string.Equals(manifest.Product, Product, StringComparison.Ordinal))
        {
            throw new ManifestValidationException($"unexpected product {manifest.Product}");
        }

        if (!string.Equals(manifest.Platform, Platform, StringComparison.Ordinal))
        {
            throw new ManifestValidationException($"unexpected platform {manifest.Platform}");
        }

        if (manifest.ReleaseSequence < 1)
        {
            throw new ManifestValidationException("releaseSequence must be positive");
        }

        if (!Version.TryParse(manifest.TargetVersion, out _))
        {
            throw new ManifestValidationException($"invalid targetVersion {manifest.TargetVersion}");
        }

        if (!Version.TryParse(manifest.MinUpdaterVersion, out _))
        {
            throw new ManifestValidationException($"invalid minUpdaterVersion {manifest.MinUpdaterVersion}");
        }

        if (manifest.BaseVersions.Count == 0)
        {
            throw new ManifestValidationException("baseVersions must not be empty");
        }

        foreach (var version in manifest.BaseVersions)
        {
            if (!Version.TryParse(version, out _))
            {
                throw new ManifestValidationException($"invalid baseVersion {version}");
            }
        }

        var payload = new Dictionary<string, ManifestFile>(StringComparer.OrdinalIgnoreCase);
        foreach (var file in manifest.Payload)
        {
            ValidateFile(file);
            if (!payload.TryAdd(file.Path, file))
            {
                throw new ManifestValidationException($"duplicate payload path (case-insensitive): {file.Path}");
            }
        }

        var migrations = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (var migration in manifest.Migrations)
        {
            PathPolicy.ValidateTargetPath(migration.Path);
            if (!migration.Path.StartsWith("server/migrations/", StringComparison.Ordinal)
                || !migration.Path.EndsWith(".sql", StringComparison.OrdinalIgnoreCase))
            {
                throw new ManifestValidationException($"migration path is not server/migrations/*.sql: {migration.Path}");
            }

            var fileName = migration.Path.Split('/').Last();
            if (string.Equals(fileName, "schema.sql", StringComparison.OrdinalIgnoreCase)
                || fileName.Contains("_down.sql", StringComparison.OrdinalIgnoreCase)
                || fileName.Contains("purge", StringComparison.OrdinalIgnoreCase))
            {
                throw new ManifestValidationException($"forbidden migration file: {migration.Path}");
            }

            if (!migrations.Add(migration.Path))
            {
                throw new ManifestValidationException($"duplicate migration path: {migration.Path}");
            }

            if (!payload.TryGetValue(migration.Path, out var payloadFile))
            {
                throw new ManifestValidationException($"migration is not in payload: {migration.Path}");
            }

            if (migration.Size != payloadFile.Size
                || !string.Equals(migration.Sha256, payloadFile.Sha256, StringComparison.Ordinal))
            {
                throw new ManifestValidationException($"migration does not match payload: {migration.Path}");
            }
        }

        foreach (var file in manifest.Payload)
        {
            if (file.Path.StartsWith("server/migrations/", StringComparison.Ordinal)
                && file.Path.EndsWith(".sql", StringComparison.OrdinalIgnoreCase)
                && !string.Equals(file.Path, "server/migrations/schema.sql", StringComparison.Ordinal)
                && !migrations.Contains(file.Path))
            {
                throw new ManifestValidationException(
                    $"migration SQL is not listed in migrations[]: {file.Path}");
            }
        }

        var deletionPaths = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (var deletion in manifest.Deletions)
        {
            PathPolicy.ValidateTargetPath(deletion.Path);
            ValidateHashAndSize(deletion.Path, deletion.Size, deletion.Sha256);
            if (!deletionPaths.Add(deletion.Path))
            {
                throw new ManifestValidationException($"duplicate deletion path (case-insensitive): {deletion.Path}");
            }

            if (payload.ContainsKey(deletion.Path))
            {
                throw new ManifestValidationException($"path is both payload and deletion: {deletion.Path}");
            }
        }
    }

    public static void ValidateForCurrentState(
        UpdateManifest manifest,
        string currentVersion,
        long currentReleaseSequence,
        string updaterVersion)
    {
        if (!Version.TryParse(currentVersion, out var current))
        {
            throw new ManifestValidationException($"invalid current version {currentVersion}");
        }

        if (!Version.TryParse(manifest.TargetVersion, out var target) || target <= current)
        {
            throw new ManifestValidationException($"targetVersion must be greater than current: {manifest.TargetVersion} <= {currentVersion}");
        }

        if (!manifest.BaseVersions.Any(v => Version.TryParse(v, out var baseVersion) && baseVersion == current))
        {
            throw new ManifestValidationException($"current version {currentVersion} is not in baseVersions");
        }

        if (manifest.ReleaseSequence != currentReleaseSequence + 1)
        {
            throw new ManifestValidationException(
                $"releaseSequence must be exactly current+1: manifest={manifest.ReleaseSequence}, current={currentReleaseSequence}");
        }

        if (!Version.TryParse(manifest.MinUpdaterVersion, out var minUpdater)
            || !Version.TryParse(updaterVersion, out var updater)
            || updater < minUpdater)
        {
            throw new ManifestValidationException(
                $"updater {updaterVersion} is below minUpdaterVersion {manifest.MinUpdaterVersion}");
        }
    }

    private static void ValidateFile(ManifestFile file)
    {
        PathPolicy.ValidateTargetPath(file.Path);
        ValidateHashAndSize(file.Path, file.Size, file.Sha256);
        if (!AllowedKinds.Contains(file.Kind))
        {
            throw new ManifestValidationException($"unsupported file kind {file.Kind}: {file.Path}");
        }
    }

    private static void ValidateHashAndSize(string path, long size, string sha256)
    {
        if (size < 0)
        {
            throw new ManifestValidationException($"negative size: {path}");
        }

        if (!LowerHexSha256().IsMatch(sha256))
        {
            throw new ManifestValidationException($"sha256 must be 64 lowercase hex characters: {path}");
        }
    }
}

public sealed class ManifestValidationException : Exception
{
    public ManifestValidationException(string message)
        : base(message)
    {
    }
}
