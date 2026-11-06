using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.Json.Serialization;

namespace Lishoufu.Updater.Core.State;

public sealed class InstallationStateStore
{
    private static readonly JsonSerializerOptions StrictJson = new()
    {
        PropertyNameCaseInsensitive = false,
        UnmappedMemberHandling = JsonUnmappedMemberHandling.Disallow,
        ReadCommentHandling = JsonCommentHandling.Disallow,
        AllowTrailingCommas = false,
    };

    private static readonly UTF8Encoding Utf8NoBom = new(false, true);

    public InstallationStateStore(string dataRoot)
    {
        DataRoot = Path.GetFullPath(dataRoot);
        UpgradeRoot = Path.Combine(DataRoot, "upgrade");
        InstalledPath = Path.Combine(UpgradeRoot, "installed.json");
        InstallationPath = Path.Combine(DataRoot, "config", "installation.json");
    }

    public string DataRoot { get; }

    public string UpgradeRoot { get; }

    public string InstalledPath { get; }

    public string InstallationPath { get; }

    public InstallationState Load(string installRoot)
    {
        if (!File.Exists(InstalledPath))
        {
            throw new InstallationStateException("installed.json is missing; a full-package baseline is required");
        }

        var document = JsonSerializer.Deserialize<InstalledDocument>(File.ReadAllBytes(InstalledPath), StrictJson)
            ?? throw new InstallationStateException("installed.json is empty");
        if (document.SchemaVersion != 1)
        {
            throw new InstallationStateException($"unsupported installed.json schemaVersion {document.SchemaVersion}");
        }

        if (document.ReleaseSequence < 1 || !Version.TryParse(document.ProductVersion, out _))
        {
            throw new InstallationStateException("installed.json has invalid version or releaseSequence");
        }

        var mirrorVersion = ReadMirrorVersion();
        if (!string.Equals(mirrorVersion, document.ProductVersion, StringComparison.Ordinal))
        {
            throw new InstallationStateException(
                $"installation.json productVersion {mirrorVersion} conflicts with installed.json {document.ProductVersion}");
        }

        return new InstallationState(
            document.ProductVersion,
            document.ReleaseSequence,
            Path.GetFullPath(installRoot),
            DataRoot);
    }

    public void Save(
        InstallationState state,
        string packageSha256,
        string manifestSha256,
        string manifestKeyId,
        string sha256SumsKeyId)
    {
        if (!Version.TryParse(state.ProductVersion, out _))
        {
            throw new InstallationStateException($"invalid state version {state.ProductVersion}");
        }

        if (state.ReleaseSequence < 1)
        {
            throw new InstallationStateException("releaseSequence must be positive");
        }

        var currentMirror = ReadMirrorVersion();
        var document = new InstalledDocument
        {
            SchemaVersion = 1,
            ProductVersion = state.ProductVersion,
            ReleaseSequence = state.ReleaseSequence,
            InstalledAt = DateTimeOffset.Now.ToString("O"),
            InstallRoot = Path.GetFullPath(state.InstallRoot),
            DataRoot = DataRoot,
            PackageSha256 = packageSha256,
            ManifestSha256 = manifestSha256,
            ManifestKeyId = manifestKeyId,
            Sha256SumsKeyId = sha256SumsKeyId,
        };
        var installedBytes = Utf8NoBom.GetBytes(JsonSerializer.Serialize(document, new JsonSerializerOptions
        {
            WriteIndented = true,
        }));

        // Keep the mirror readable before making the authoritative state change.
        // A failed mirror write leaves installed.json at its previous value.
        WriteMirrorVersion(state.ProductVersion);

        try
        {
            AtomicFile.WriteAtomic(InstalledPath, installedBytes);
        }
        catch
        {
            try
            {
                WriteMirrorVersion(currentMirror);
            }
            catch
            {
                // Preserve the original failure.
            }

            throw;
        }
    }

    public void CreateBaseline(string productVersion, long releaseSequence, string installRoot)
    {
        if (!Version.TryParse(productVersion, out _) || releaseSequence < 1)
        {
            throw new InstallationStateException("invalid baseline version or sequence");
        }

        var document = new InstalledDocument
        {
            SchemaVersion = 1,
            ProductVersion = productVersion,
            ReleaseSequence = releaseSequence,
            InstalledAt = DateTimeOffset.Now.ToString("O"),
            InstallRoot = Path.GetFullPath(installRoot),
            DataRoot = DataRoot,
            PackageSha256 = "baseline",
            ManifestSha256 = "baseline",
            ManifestKeyId = "baseline",
            Sha256SumsKeyId = "baseline",
        };
        var installedBytes = Utf8NoBom.GetBytes(JsonSerializer.Serialize(document, new JsonSerializerOptions
        {
            WriteIndented = true,
        }));
        WriteMirrorVersion(productVersion);
        AtomicFile.WriteAtomic(InstalledPath, installedBytes);
    }

    private string ReadMirrorVersion()
    {
        if (!File.Exists(InstallationPath))
        {
            throw new InstallationStateException("installation.json is missing");
        }

        JsonNode root;
        try
        {
            root = JsonNode.Parse(File.ReadAllBytes(InstallationPath))
                ?? throw new InstallationStateException("installation.json is empty");
        }
        catch (JsonException ex)
        {
            throw new InstallationStateException("installation.json is not valid JSON", ex);
        }

        if (root is not JsonObject obj || obj["productVersion"] is not JsonValue value || !value.TryGetValue<string>(out var version))
        {
            throw new InstallationStateException("installation.json productVersion is missing or invalid");
        }

        return version;
    }

    private void WriteMirrorVersion(string productVersion)
    {
        JsonObject root;
        try
        {
            root = JsonNode.Parse(File.ReadAllBytes(InstallationPath)) as JsonObject
                ?? throw new InstallationStateException("installation.json is not an object");
        }
        catch (JsonException ex)
        {
            throw new InstallationStateException("installation.json is not valid JSON", ex);
        }

        root["productVersion"] = productVersion;
        var bytes = Utf8NoBom.GetBytes(root.ToJsonString(new JsonSerializerOptions
        {
            WriteIndented = true,
        }));
        AtomicFile.WriteAtomic(InstallationPath, bytes);
    }

    private sealed class InstalledDocument
    {
        [JsonPropertyName("schemaVersion")]
        public int SchemaVersion { get; init; }

        [JsonPropertyName("productVersion")]
        public string ProductVersion { get; init; } = string.Empty;

        [JsonPropertyName("releaseSequence")]
        public long ReleaseSequence { get; init; }

        [JsonPropertyName("installedAt")]
        public string InstalledAt { get; init; } = string.Empty;

        [JsonPropertyName("installRoot")]
        public string InstallRoot { get; init; } = string.Empty;

        [JsonPropertyName("dataRoot")]
        public string DataRoot { get; init; } = string.Empty;

        [JsonPropertyName("packageSha256")]
        public string PackageSha256 { get; init; } = string.Empty;

        [JsonPropertyName("manifestSha256")]
        public string ManifestSha256 { get; init; } = string.Empty;

        [JsonPropertyName("manifestKeyId")]
        public string ManifestKeyId { get; init; } = string.Empty;

        [JsonPropertyName("sha256SumsKeyId")]
        public string Sha256SumsKeyId { get; init; } = string.Empty;
    }
}

public sealed class InstallationStateException : Exception
{
    public InstallationStateException(string message)
        : base(message)
    {
    }

    public InstallationStateException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
