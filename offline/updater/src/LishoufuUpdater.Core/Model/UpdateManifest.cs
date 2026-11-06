using System.Text.Json.Serialization;

namespace Lishoufu.Updater.Core.Model;

public sealed class UpdateManifest
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; }

    [JsonPropertyName("product")]
    public string Product { get; init; } = string.Empty;

    [JsonPropertyName("platform")]
    public string Platform { get; init; } = string.Empty;

    [JsonPropertyName("releaseSequence")]
    public long ReleaseSequence { get; init; }

    [JsonPropertyName("baseVersions")]
    public List<string> BaseVersions { get; init; } = new();

    [JsonPropertyName("targetVersion")]
    public string TargetVersion { get; init; } = string.Empty;

    [JsonPropertyName("minUpdaterVersion")]
    public string MinUpdaterVersion { get; init; } = string.Empty;

    [JsonPropertyName("migrations")]
    public List<ManifestMigration> Migrations { get; init; } = new();

    [JsonPropertyName("payload")]
    public List<ManifestFile> Payload { get; init; } = new();

    [JsonPropertyName("deletions")]
    public List<ManifestDeletion> Deletions { get; init; } = new();
}

public sealed class ManifestMigration
{
    [JsonPropertyName("path")]
    public string Path { get; init; } = string.Empty;

    [JsonPropertyName("size")]
    public long Size { get; init; }

    [JsonPropertyName("sha256")]
    public string Sha256 { get; init; } = string.Empty;
}

public sealed class ManifestFile
{
    [JsonPropertyName("path")]
    public string Path { get; init; } = string.Empty;

    [JsonPropertyName("size")]
    public long Size { get; init; }

    [JsonPropertyName("sha256")]
    public string Sha256 { get; init; } = string.Empty;

    [JsonPropertyName("kind")]
    public string Kind { get; init; } = string.Empty;
}

public sealed class ManifestDeletion
{
    [JsonPropertyName("path")]
    public string Path { get; init; } = string.Empty;

    [JsonPropertyName("size")]
    public long Size { get; init; }

    [JsonPropertyName("sha256")]
    public string Sha256 { get; init; } = string.Empty;
}
