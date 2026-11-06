using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Platform;
using Lishoufu.Updater.Core.Package;

namespace Lishoufu.Updater.PackageTool;

internal static class Program
{
    private static int Main(string[] args)
    {
        try
        {
            if (args.Length == 0 || args[0] is "-h" or "--help" or "help")
            {
                PrintUsage();
                return 0;
            }

            return args[0] switch
            {
                "keygen" => Keygen(args.Skip(1).ToArray()),
                "build" => Build(args.Skip(1).ToArray()),
                _ => Fail($"unknown command: {args[0]}"),
            };
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine("PACKAGE_FAIL " + ex.Message);
            return 2;
        }
    }

    private static int Keygen(string[] args)
    {
        var options = Parse(args);
        var outDir = Required(options, "out-dir");
        if (!options.ContainsKey("test-only"))
        {
            throw new ArgumentException("keygen requires --test-only; private keys may only be written by the test tool");
        }

        Directory.CreateDirectory(outDir);
        var manifestKeyId = options.TryGetValue("manifest-key-id", out var m) ? m : "off07-test-manifest";
        var sumsKeyId = options.TryGetValue("sums-key-id", out var s) ? s : "off07-test-sums";
        var (manifestPrivate, _) = Ed25519Crypto.GenerateKeyPair();
        var (sumsPrivate, _) = Ed25519Crypto.GenerateKeyPair();

        var manifestPrivatePath = Path.Combine(outDir, "manifest-private.key");
        var sumsPrivatePath = Path.Combine(outDir, "sums-private.key");
        var keyRingPath = Path.Combine(outDir, "key-ring.json");
        try
        {
            File.WriteAllText(manifestPrivatePath, Convert.ToBase64String(manifestPrivate) + "\n", Encoding.ASCII);
            File.WriteAllText(sumsPrivatePath, Convert.ToBase64String(sumsPrivate) + "\n", Encoding.ASCII);
            RestrictPrivateKeyAcl(manifestPrivatePath);
            RestrictPrivateKeyAcl(sumsPrivatePath);

            var keyRing = BuildKeyRing(manifestKeyId, manifestPrivate, sumsKeyId, sumsPrivate);
            File.WriteAllText(keyRingPath, PackageBuilder.SerializeKeyRing(keyRing) + "\n", new UTF8Encoding(false));
        }
        catch
        {
            TryDelete(manifestPrivatePath);
            TryDelete(sumsPrivatePath);
            TryDelete(keyRingPath);
            throw;
        }
        Console.WriteLine(JsonSerializer.Serialize(new
        {
            ok = true,
            manifestKeyId,
            sumsKeyId,
            keyRing = Path.Combine(outDir, "key-ring.json"),
        }, new JsonSerializerOptions { WriteIndented = true }));
        return 0;
    }

    private static int Build(string[] args)
    {
        var options = Parse(args);
        var source = Required(options, "source");
        var output = Required(options, "out");
        var keysDir = Required(options, "keys-dir");
        var workDir = Required(options, "work-dir");
        var baseVersion = Required(options, "base");
        var targetVersion = Required(options, "target");
        var minUpdater = Required(options, "min-updater");
        if (!long.TryParse(Required(options, "sequence"), out var sequence))
        {
            throw new ArgumentException("--sequence must be an integer");
        }

        var keyRing = UpdateKeyRing.Load(Path.Combine(keysDir, "key-ring.json"));
        var manifestKey = keyRing.GetKey(
            options.TryGetValue("manifest-key-id", out var manifestKeyId)
                ? manifestKeyId
                : FindRole(keyRing, "manifest").KeyId,
            "manifest");
        var sumsKey = keyRing.GetKey(
            options.TryGetValue("sums-key-id", out var sumsKeyId)
                ? sumsKeyId
                : FindRole(keyRing, "sums").KeyId,
            "sums");
        var manifestPrivate = PackageBuilder.LoadPrivateKey(Path.Combine(keysDir, "manifest-private.key"));
        var sumsPrivate = PackageBuilder.LoadPrivateKey(Path.Combine(keysDir, "sums-private.key"));

        var migrations = options.TryGetValue("migrations", out var migrationsText)
            ? migrationsText.Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries)
            : Array.Empty<string>();

        var result = PackageBuilder.Build(new PackageBuildOptions(
            SourceRoot: source,
            OutputPackage: output,
            ManifestPrivateKey: manifestPrivate,
            ManifestKeyId: manifestKey.KeyId,
            Sha256SumsPrivateKey: sumsPrivate,
            Sha256SumsKeyId: sumsKey.KeyId,
            BaseVersion: baseVersion,
            TargetVersion: targetVersion,
            ReleaseSequence: sequence,
            MinUpdaterVersion: minUpdater,
            WorkDirectory: workDir,
            MigrationPaths: migrations));

        Console.WriteLine(JsonSerializer.Serialize(new
        {
            ok = true,
            package = result.PackagePath,
            packageSha256 = result.PackageSha256,
            manifestKeyId = result.ManifestKeyId,
            sha256SumsKeyId = result.Sha256SumsKeyId,
            targetVersion = result.Manifest.TargetVersion,
            releaseSequence = result.Manifest.ReleaseSequence,
            payloadFiles = result.Manifest.Payload.Count,
        }, new JsonSerializerOptions { WriteIndented = true }));
        return 0;
    }

    private static UpdateKeyRing BuildKeyRing(string manifestKeyId, byte[] manifestPrivate, string sumsKeyId, byte[] sumsPrivate)
    {
        var manifestPublic = Ed25519Crypto.GetPublicKey(manifestPrivate);
        var sumsPublic = Ed25519Crypto.GetPublicKey(sumsPrivate);
        return new UpdateKeyRing
        {
            SchemaVersion = 1,
            Keys = new List<UpdateKey>
            {
                new()
                {
                    KeyId = manifestKeyId,
                    Role = "manifest",
                    Alg = "ed25519",
                    PublicKeyBase64 = Convert.ToBase64String(manifestPublic),
                    PublicKeySha256 = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(manifestPublic)).ToLowerInvariant(),
                },
                new()
                {
                    KeyId = sumsKeyId,
                    Role = "sums",
                    Alg = "ed25519",
                    PublicKeyBase64 = Convert.ToBase64String(sumsPublic),
                    PublicKeySha256 = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(sumsPublic)).ToLowerInvariant(),
                },
            },
        };
    }

    private static UpdateKey FindRole(UpdateKeyRing ring, string role)
    {
        var matches = ring.Keys.Where(k => string.Equals(k.Role, role, StringComparison.Ordinal)).ToList();
        if (matches.Count != 1)
        {
            throw new InvalidOperationException($"key ring must contain exactly one {role} key");
        }

        return matches[0];
    }

    private static void RestrictPrivateKeyAcl(string path)
    {
        if (!OperatingSystem.IsWindows())
        {
            throw new PlatformToolException("test private-key ACL restriction requires Windows");
        }

        var identity = Environment.UserDomainName + "\\" + Environment.UserName;
        var psi = new System.Diagnostics.ProcessStartInfo(SystemToolPaths.Icacls)
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };
        psi.ArgumentList.Add(path);
        psi.ArgumentList.Add("/inheritance:r");
        psi.ArgumentList.Add("/grant:r");
        psi.ArgumentList.Add(identity + ":F");
        psi.ArgumentList.Add("SYSTEM:F");
        psi.ArgumentList.Add("/C");
        using var process = System.Diagnostics.Process.Start(psi)
            ?? throw new PlatformToolException("cannot start icacls for test key ACL");
        process.WaitForExit();
        if (process.ExitCode != 0)
        {
            throw new PlatformToolException("cannot restrict test private-key ACL");
        }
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
            // Best effort after a keygen failure.
        }
    }

    private static Dictionary<string, string> Parse(string[] args)
    {
        var result = new Dictionary<string, string>(StringComparer.Ordinal);
        for (var i = 0; i < args.Length; i++)
        {
            var arg = args[i];
            if (!arg.StartsWith("--", StringComparison.Ordinal))
            {
                throw new ArgumentException($"unexpected argument: {arg}");
            }

            var name = arg[2..];
            if (i + 1 >= args.Length || args[i + 1].StartsWith("--", StringComparison.Ordinal))
            {
                result[name] = "true";
                continue;
            }

            result[name] = args[++i];
        }

        return result;
    }

    private static string Required(IReadOnlyDictionary<string, string> options, string name)
    {
        if (!options.TryGetValue(name, out var value) || string.IsNullOrWhiteSpace(value))
        {
            throw new ArgumentException($"missing --{name}");
        }

        return value;
    }

    private static int Fail(string message)
    {
        Console.Error.WriteLine("PACKAGE_FAIL " + message);
        return 2;
    }

    private static void PrintUsage()
    {
        Console.WriteLine(
            "LishoufuPackageTool keygen --out-dir <dir> [--manifest-key-id id] [--sums-key-id id]\n" +
            "LishoufuPackageTool build --source <dir> --out <zip> --keys-dir <dir> " +
            "--base <version> --target <version> --sequence <n> --min-updater <version> " +
            "--work-dir <dir> [--migrations path1,path2]");
    }
}
