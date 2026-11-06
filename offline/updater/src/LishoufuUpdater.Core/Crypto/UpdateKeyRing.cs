using System.Security.Cryptography;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace Lishoufu.Updater.Core.Crypto;

public sealed class UpdateKeyRing
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; }

    [JsonPropertyName("keys")]
    public List<UpdateKey> Keys { get; init; } = new();

    public UpdateKey GetKey(string keyId, string requiredRole)
    {
        var matches = Keys.Where(k => string.Equals(k.KeyId, keyId, StringComparison.Ordinal)).ToList();
        if (matches.Count != 1)
        {
            throw new KeyRingException($"keyId is missing or duplicated: {keyId}");
        }

        var key = matches[0];
        if (!string.Equals(key.Role, requiredRole, StringComparison.Ordinal))
        {
            throw new KeyRingException($"keyId {keyId} has role {key.Role}, expected {requiredRole}");
        }

        if (!string.Equals(key.Alg, "ed25519", StringComparison.Ordinal))
        {
            throw new KeyRingException($"keyId {keyId} uses unsupported algorithm {key.Alg}");
        }

        if (key.PublicKey.Length != Ed25519Crypto.PublicKeySize)
        {
            throw new KeyRingException($"keyId {keyId} public key is not 32 bytes");
        }

        var actual = Convert.ToHexString(SHA256.HashData(key.PublicKey)).ToLowerInvariant();
        if (!string.Equals(actual, key.PublicKeySha256, StringComparison.Ordinal))
        {
            throw new KeyRingException($"keyId {keyId} public key SHA-256 mismatch");
        }

        return key;
    }

    public static UpdateKeyRing Parse(ReadOnlySpan<byte> json)
    {
        var options = new JsonSerializerOptions
        {
            PropertyNameCaseInsensitive = false,
            UnmappedMemberHandling = JsonUnmappedMemberHandling.Disallow,
            ReadCommentHandling = JsonCommentHandling.Disallow,
            AllowTrailingCommas = false,
        };

        var ring = JsonSerializer.Deserialize<UpdateKeyRing>(json, options)
            ?? throw new KeyRingException("empty key ring");
        if (ring.SchemaVersion != 1)
        {
            throw new KeyRingException($"unsupported key ring schemaVersion {ring.SchemaVersion}");
        }

        if (ring.Keys.Count == 0)
        {
            throw new KeyRingException("key ring has no keys");
        }

        return ring;
    }

    public static UpdateKeyRing Load(string path)
    {
        return Parse(File.ReadAllBytes(path));
    }
}

public sealed class UpdateKey
{
    [JsonPropertyName("keyId")]
    public string KeyId { get; init; } = string.Empty;

    [JsonPropertyName("role")]
    public string Role { get; init; } = string.Empty;

    [JsonPropertyName("alg")]
    public string Alg { get; init; } = "ed25519";

    [JsonPropertyName("publicKeyBase64")]
    public string PublicKeyBase64 { get; init; } = string.Empty;

    [JsonPropertyName("publicKeySha256")]
    public string PublicKeySha256 { get; init; } = string.Empty;

    [JsonIgnore]
    public byte[] PublicKey =>
        Convert.FromBase64String(PublicKeyBase64);
}

public sealed class KeyRingException : Exception
{
    public KeyRingException(string message)
        : base(message)
    {
    }
}
