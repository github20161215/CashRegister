using System.Text.Json;
using System.Text.Json.Serialization;

namespace Lishoufu.Updater.Core.Crypto;

public sealed class ManifestSignatureEnvelope
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; }

    [JsonPropertyName("alg")]
    public string Alg { get; init; } = string.Empty;

    [JsonPropertyName("keyId")]
    public string KeyId { get; init; } = string.Empty;

    [JsonPropertyName("canonicalization")]
    public string Canonicalization { get; init; } = string.Empty;

    [JsonPropertyName("canonicalizer")]
    public CanonicalizerInfo Canonicalizer { get; init; } = new();

    [JsonPropertyName("signature")]
    public string Signature { get; init; } = string.Empty;

    public void Validate()
    {
        if (SchemaVersion != 1 || !string.Equals(Alg, "ed25519", StringComparison.Ordinal))
        {
            throw new SignatureException("unsupported manifest signature envelope");
        }

        if (!string.Equals(Canonicalization, "RFC8785", StringComparison.Ordinal)
            || !string.Equals(Canonicalizer.Name, "canonicalize", StringComparison.Ordinal)
            || !string.Equals(Canonicalizer.Version, "5.1.0", StringComparison.Ordinal))
        {
            throw new SignatureException("manifest signature canonicalizer must be canonicalize@5.1.0");
        }
    }
}

public sealed class RawSignatureEnvelope
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; }

    [JsonPropertyName("alg")]
    public string Alg { get; init; } = string.Empty;

    [JsonPropertyName("keyId")]
    public string KeyId { get; init; } = string.Empty;

    [JsonPropertyName("target")]
    public string Target { get; init; } = string.Empty;

    [JsonPropertyName("signature")]
    public string Signature { get; init; } = string.Empty;

    public void Validate(string expectedTarget)
    {
        if (SchemaVersion != 1
            || !string.Equals(Alg, "ed25519", StringComparison.Ordinal)
            || !string.Equals(Target, expectedTarget, StringComparison.Ordinal))
        {
            throw new SignatureException("unsupported raw signature envelope");
        }
    }
}

public sealed class CanonicalizerInfo
{
    [JsonPropertyName("name")]
    public string Name { get; init; } = string.Empty;

    [JsonPropertyName("version")]
    public string Version { get; init; } = string.Empty;
}

public static class SignatureEnvelopeParser
{
    private static readonly JsonSerializerOptions Options = new()
    {
        PropertyNameCaseInsensitive = false,
        UnmappedMemberHandling = JsonUnmappedMemberHandling.Disallow,
        ReadCommentHandling = JsonCommentHandling.Disallow,
        AllowTrailingCommas = false,
    };

    public static ManifestSignatureEnvelope ParseManifest(ReadOnlySpan<byte> json)
    {
        var envelope = JsonSerializer.Deserialize<ManifestSignatureEnvelope>(json, Options)
            ?? throw new SignatureException("empty manifest signature");
        envelope.Validate();
        return envelope;
    }

    public static RawSignatureEnvelope ParseRaw(ReadOnlySpan<byte> json, string expectedTarget)
    {
        var envelope = JsonSerializer.Deserialize<RawSignatureEnvelope>(json, Options)
            ?? throw new SignatureException("empty raw signature");
        envelope.Validate(expectedTarget);
        return envelope;
    }
}

public sealed class SignatureException : Exception
{
    public SignatureException(string message)
        : base(message)
    {
    }
}
