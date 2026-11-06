namespace Lishoufu.Updater.Core.Crypto;

/// <summary>
/// Public verification keys compiled into the updater. Production apply must
/// not accept a caller-supplied key-ring file; the external file is a
/// development-only verify input.
///
/// These are the approved OFF-07 D01 test-only keys. Real production keys are
/// an OFF-08/formal-release custody change.
/// </summary>
public static class EmbeddedUpdateKeyRing
{
    public const string ManifestKeyId = "off07-test-manifest-20261101";
    public const string SumsKeyId = "off07-test-sums-20261101";
    private const string ManifestPublicKey = "d6+F53qoiZ3Yf5XyGb+AumzXYip71H54fcu6iHI9b80=";
    private const string ManifestPublicKeySha256 = "28a831750b447489424646201a9da0af7aeeb5d861cb935ba9058ac30c68b337";
    private const string SumsPublicKey = "88qFMcR83OYpmxbYtG4vrybjvgbfhuF4RnLocAE+phg=";
    private const string SumsPublicKeySha256 = "062d44c8a2fc916abca122767087aea3b6f63b4495830b50f9abb04656f1e181";

    public static UpdateKeyRing Load()
    {
        var ring = new UpdateKeyRing
        {
            SchemaVersion = 1,
            Keys = new List<UpdateKey>
            {
                new()
                {
                    KeyId = ManifestKeyId,
                    Role = "manifest",
                    Alg = "ed25519",
                    PublicKeyBase64 = ManifestPublicKey,
                    PublicKeySha256 = ManifestPublicKeySha256,
                },
                new()
                {
                    KeyId = SumsKeyId,
                    Role = "sums",
                    Alg = "ed25519",
                    PublicKeyBase64 = SumsPublicKey,
                    PublicKeySha256 = SumsPublicKeySha256,
                },
            },
        };

        // Fail immediately if the compiled constants no longer form a valid ring.
        ring.GetKey(ManifestKeyId, "manifest");
        ring.GetKey(SumsKeyId, "sums");
        return ring;
    }
}
