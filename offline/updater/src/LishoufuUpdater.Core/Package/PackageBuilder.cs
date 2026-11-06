using System.IO.Compression;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Json;
using Lishoufu.Updater.Core.Model;
using Lishoufu.Updater.Core.Validation;

namespace Lishoufu.Updater.Core.Package;

public sealed record PackageBuildOptions(
    string SourceRoot,
    string OutputPackage,
    byte[] ManifestPrivateKey,
    string ManifestKeyId,
    byte[] Sha256SumsPrivateKey,
    string Sha256SumsKeyId,
    string BaseVersion,
    string TargetVersion,
    long ReleaseSequence,
    string MinUpdaterVersion,
    string WorkDirectory,
    IReadOnlyList<string>? MigrationPaths = null,
    IReadOnlyList<ManifestDeletion>? Deletions = null);

public sealed class PackageBuildResult
{
    public required string PackagePath { get; init; }
    public required UpdateManifest Manifest { get; init; }
    public required UpdateKeyRing KeyRing { get; init; }
    public required string PackageSha256 { get; init; }
    public required string ManifestKeyId { get; init; }
    public required string Sha256SumsKeyId { get; init; }
}

public static class PackageBuilder
{
    private static readonly JsonSerializerOptions JsonOptions = new()
    {
        WriteIndented = false,
        DefaultIgnoreCondition = System.Text.Json.Serialization.JsonIgnoreCondition.Never,
    };

    private static readonly UTF8Encoding Utf8NoBom = new(false, true);

    public static PackageBuildResult Build(PackageBuildOptions options)
    {
        var sourceRoot = Path.GetFullPath(options.SourceRoot);
        if (!Directory.Exists(sourceRoot))
        {
            throw new PackageException($"source root not found: {sourceRoot}");
        }

        if (!Version.TryParse(options.BaseVersion, out _)
            || !Version.TryParse(options.TargetVersion, out _)
            || !Version.TryParse(options.MinUpdaterVersion, out _))
        {
            throw new PackageException("invalid version in package build options");
        }

        var output = Path.GetFullPath(options.OutputPackage);
        Directory.CreateDirectory(Path.GetDirectoryName(output) ?? ".");

        var buildRoot = Path.Combine(
            Path.GetFullPath(options.WorkDirectory),
            "build-" + Guid.NewGuid().ToString("N"));
        var payloadRoot = Path.Combine(buildRoot, "payload");
        Directory.CreateDirectory(payloadRoot);

        try
        {
            var payload = new List<ManifestFile>();
            var sourceFiles = EnumerateSourceFiles(sourceRoot);
            foreach (var source in sourceFiles)
            {
                var targetPath = source.RelativePath;
                PathPolicy.ValidateTargetPath(targetPath);
                var destination = Path.Combine(payloadRoot, targetPath.Replace('/', Path.DirectorySeparatorChar));
                Directory.CreateDirectory(Path.GetDirectoryName(destination) ?? payloadRoot);
                File.Copy(source.FullPath, destination, overwrite: false);
                var info = new FileInfo(destination);
                payload.Add(new ManifestFile
                {
                    Path = targetPath,
                    Size = info.Length,
                    Sha256 = ComputeFileSha256(destination),
                    Kind = KindFor(targetPath),
                });
            }

            payload.Sort((a, b) => string.CompareOrdinal(a.Path, b.Path));
            var migrationPaths = options.MigrationPaths ?? Array.Empty<string>();
            var migrations = new List<ManifestMigration>();
            foreach (var migrationPath in migrationPaths)
            {
                PathPolicy.ValidateTargetPath(migrationPath);
                var payloadFile = payload.SingleOrDefault(f => string.Equals(f.Path, migrationPath, StringComparison.Ordinal))
                    ?? throw new PackageException($"migration not in source payload: {migrationPath}");
                migrations.Add(new ManifestMigration
                {
                    Path = payloadFile.Path,
                    Size = payloadFile.Size,
                    Sha256 = payloadFile.Sha256,
                });
            }

            var manifest = new UpdateManifest
            {
                SchemaVersion = 1,
                Product = ManifestValidator.Product,
                Platform = ManifestValidator.Platform,
                ReleaseSequence = options.ReleaseSequence,
                BaseVersions = new List<string> { options.BaseVersion },
                TargetVersion = options.TargetVersion,
                MinUpdaterVersion = options.MinUpdaterVersion,
                Migrations = migrations,
                Payload = payload,
                Deletions = options.Deletions?.ToList() ?? new List<ManifestDeletion>(),
            };
            ManifestValidator.Validate(manifest);

            var manifestBytes = Utf8NoBom.GetBytes(JsonSerializer.Serialize(manifest, JsonOptions));
            var canonicalManifest = JcsCanonicalizer.Canonicalize(manifestBytes);
            var manifestSignature = Ed25519Crypto.Sign(options.ManifestPrivateKey, canonicalManifest);
            var manifestEnvelope = new ManifestSignatureEnvelope
            {
                SchemaVersion = 1,
                Alg = "ed25519",
                KeyId = options.ManifestKeyId,
                Canonicalization = "RFC8785",
                Canonicalizer = new CanonicalizerInfo { Name = "canonicalize", Version = "5.1.0" },
                Signature = Convert.ToBase64String(manifestSignature),
            };
            var manifestSigBytes = Utf8NoBom.GetBytes(JsonSerializer.Serialize(manifestEnvelope, JsonOptions));
            File.WriteAllBytes(Path.Combine(buildRoot, "manifest.json"), manifestBytes);
            File.WriteAllBytes(Path.Combine(buildRoot, "manifest.sig"), manifestSigBytes);

            var sums = BuildSums(buildRoot, payload, manifestBytes, manifestSigBytes);
            var sumsBytes = Utf8NoBom.GetBytes(sums);
            var sumsSignature = Ed25519Crypto.Sign(options.Sha256SumsPrivateKey, sumsBytes);
            var sumsEnvelope = new RawSignatureEnvelope
            {
                SchemaVersion = 1,
                Alg = "ed25519",
                KeyId = options.Sha256SumsKeyId,
                Target = "SHA256SUMS",
                Signature = Convert.ToBase64String(sumsSignature),
            };
            var sumsSigBytes = Utf8NoBom.GetBytes(JsonSerializer.Serialize(sumsEnvelope, JsonOptions));
            File.WriteAllBytes(Path.Combine(buildRoot, "SHA256SUMS"), sumsBytes);
            File.WriteAllBytes(Path.Combine(buildRoot, "SHA256SUMS.sig"), sumsSigBytes);

            if (File.Exists(output))
            {
                File.Delete(output);
            }

            using (var zipStream = new FileStream(output, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            using (var archive = new ZipArchive(zipStream, ZipArchiveMode.Create))
            {
                foreach (var file in EnumerateFiles(buildRoot))
                {
                    var entryName = Path.GetRelativePath(buildRoot, file).Replace('\\', '/');
                    if (entryName.StartsWith("payload/", StringComparison.Ordinal) || RootPackageFiles.Contains(entryName))
                    {
                        var entry = archive.CreateEntry(entryName, CompressionLevel.Optimal);
                        using var entryStream = entry.Open();
                        using var source = File.OpenRead(file);
                        source.CopyTo(entryStream);
                    }
                }
            }

            var keyRing = new UpdateKeyRing
            {
                SchemaVersion = 1,
                Keys = new List<UpdateKey>
                {
                    BuildKey(options.ManifestKeyId, "manifest", options.ManifestPrivateKey),
                    BuildKey(options.Sha256SumsKeyId, "sums", options.Sha256SumsPrivateKey),
                },
            };
            keyRing.GetKey(options.ManifestKeyId, "manifest");
            keyRing.GetKey(options.Sha256SumsKeyId, "sums");

            return new PackageBuildResult
            {
                PackagePath = output,
                Manifest = manifest,
                KeyRing = keyRing,
                PackageSha256 = ComputeFileSha256(output),
                ManifestKeyId = options.ManifestKeyId,
                Sha256SumsKeyId = options.Sha256SumsKeyId,
            };
        }
        finally
        {
            TryDelete(buildRoot);
        }
    }

    public static string SerializeKeyRing(UpdateKeyRing keyRing)
    {
        return JsonSerializer.Serialize(keyRing, new JsonSerializerOptions { WriteIndented = true });
    }

    public static byte[] LoadPrivateKey(string path)
    {
        var text = File.ReadAllText(path, Encoding.ASCII).Trim();
        var key = Convert.FromBase64String(text);
        if (key.Length != Ed25519Crypto.PrivateKeySize)
        {
            throw new PackageException($"invalid Ed25519 private key length in {path}");
        }

        return key;
    }

    private static readonly HashSet<string> RootPackageFiles = new(StringComparer.Ordinal)
    {
        "manifest.json", "manifest.sig", "SHA256SUMS", "SHA256SUMS.sig",
    };

    private static IEnumerable<SourceFile> EnumerateSourceFiles(string sourceRoot)
    {
        foreach (var root in PathPolicy.AllowedRoots)
        {
            var rootPath = Path.Combine(sourceRoot, root);
            if (!Directory.Exists(rootPath))
            {
                continue;
            }

            foreach (var file in EnumerateFiles(rootPath))
            {
                var attributes = File.GetAttributes(file);
                if ((attributes & FileAttributes.ReparsePoint) != 0)
                {
                    throw new PackageException($"source contains reparse point: {file}");
                }

                var relative = Path.GetRelativePath(sourceRoot, file).Replace('\\', '/');
                yield return new SourceFile(file, relative);
            }
        }
    }

    private static IEnumerable<string> EnumerateFiles(string root)
    {
        return Directory.EnumerateFiles(root, "*", SearchOption.AllDirectories)
            .OrderBy(x => x, StringComparer.Ordinal);
    }

    private static string BuildSums(
        string buildRoot,
        IReadOnlyList<ManifestFile> payload,
        byte[] manifestBytes,
        byte[] manifestSigBytes)
    {
        var lines = new List<string>();
        foreach (var file in payload)
        {
            var path = PathPolicy.ToPackagePath(file.Path);
            var actual = Path.Combine(buildRoot, path.Replace('/', Path.DirectorySeparatorChar));
            var hash = ComputeFileSha256(actual);
            if (new FileInfo(actual).Length != file.Size || !string.Equals(hash, file.Sha256, StringComparison.Ordinal))
            {
                throw new PackageException($"source changed while building package: {file.Path}");
            }

            lines.Add($"{hash}  {path}");
        }

        lines.Add($"{Convert.ToHexString(SHA256.HashData(manifestBytes)).ToLowerInvariant()}  manifest.json");
        lines.Add($"{Convert.ToHexString(SHA256.HashData(manifestSigBytes)).ToLowerInvariant()}  manifest.sig");
        lines.Sort(StringComparer.Ordinal);
        return string.Join('\n', lines) + "\n";
    }

    private static UpdateKey BuildKey(string keyId, string role, byte[] privateKey)
    {
        var publicKey = Ed25519Crypto.GetPublicKey(privateKey);
        return new UpdateKey
        {
            KeyId = keyId,
            Role = role,
            Alg = "ed25519",
            PublicKeyBase64 = Convert.ToBase64String(publicKey),
            PublicKeySha256 = Convert.ToHexString(SHA256.HashData(publicKey)).ToLowerInvariant(),
        };
    }

    private static string KindFor(string path)
    {
        var extension = Path.GetExtension(path).ToLowerInvariant();
        if (extension == ".sql")
        {
            return "sql";
        }

        if (extension is ".exe" or ".dll")
        {
            return "executable";
        }

        if (extension is ".ps1" or ".bat" or ".cmd" or ".php")
        {
            return "script";
        }

        if (extension is ".json" or ".ini" or ".conf" or ".template" or ".xml" or ".yml" or ".yaml")
        {
            return "config";
        }

        return "asset";
    }

    private static string ComputeFileSha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    private static void TryDelete(string path)
    {
        try
        {
            if (Directory.Exists(path))
            {
                Directory.Delete(path, recursive: true);
            }
        }
        catch
        {
            // Best-effort cleanup only.
        }
    }

    private sealed record SourceFile(string FullPath, string RelativePath);
}
