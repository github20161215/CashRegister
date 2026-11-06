using System.IO.Compression;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Json;
using Lishoufu.Updater.Core.Model;
using Lishoufu.Updater.Core.State;
using Lishoufu.Updater.Core.Validation;

namespace Lishoufu.Updater.Core.Package;

public sealed class VerifiedPackage : IDisposable
{
    public required string PackagePath { get; init; }
    public required string PackageSha256 { get; init; }
    public required string ExtractedDirectory { get; init; }
    public required UpdateManifest Manifest { get; init; }
    public required string ManifestSha256 { get; init; }
    public required string ManifestKeyId { get; init; }
    public required string Sha256SumsKeyId { get; init; }
    public required string Sha256SumsSha256 { get; init; }

    public void Dispose()
    {
        TryDeleteDirectory(ExtractedDirectory);
    }

    private static void TryDeleteDirectory(string path)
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
}

public static class PackageVerifier
{
    private static readonly HashSet<string> AllowedMetadataFiles = new(StringComparer.Ordinal)
    {
        "SHA256SUMS", "SHA256SUMS.sig",
    };

    private static readonly JsonSerializerOptions ManifestJsonOptions = new()
    {
        PropertyNameCaseInsensitive = false,
        UnmappedMemberHandling = JsonUnmappedMemberHandling.Disallow,
        ReadCommentHandling = JsonCommentHandling.Disallow,
        AllowTrailingCommas = false,
    };

    public static VerifiedPackage Verify(
        string packagePath,
        UpdateKeyRing keyRing,
        string workDirectory,
        string updaterVersion,
        InstallationState? currentState = null)
    {
        var packageInfo = new FileInfo(packagePath);
        if (!packageInfo.Exists)
        {
            throw new PackageException($"package not found: {packagePath}");
        }

        if (packageInfo.Length > PackageLimits.MaxArchiveBytes)
        {
            throw new PackageException("archive exceeds maxArchiveBytes");
        }

        var packageSha256 = ComputeFileSha256(packagePath);
        using var fileStream = File.OpenRead(packagePath);
        Zip64Guard.RejectIfZip64(fileStream);

        using var archive = new ZipArchive(fileStream, ZipArchiveMode.Read, leaveOpen: false);
        var entries = ValidateEntries(archive, packageInfo.Length);
        var manifestBytes = ReadRequiredEntry(entries, "manifest.json", PackageLimits.MaxManifestBytes);
        var manifestSigBytes = ReadRequiredEntry(entries, "manifest.sig", PackageLimits.MaxManifestBytes);
        var sumsBytes = ReadRequiredEntry(entries, "SHA256SUMS", PackageLimits.MaxSha256SumsBytes);
        var sumsSigBytes = ReadRequiredEntry(entries, "SHA256SUMS.sig", PackageLimits.MaxSha256SumsBytes);

        var manifestEnvelope = SignatureEnvelopeParser.ParseManifest(manifestSigBytes);
        var manifestKey = keyRing.GetKey(manifestEnvelope.KeyId, "manifest");
        var canonicalManifest = JcsCanonicalizer.Canonicalize(manifestBytes);
        if (!VerifyEnvelopeSignature(manifestEnvelope.Signature, manifestKey.PublicKey, canonicalManifest))
        {
            throw new PackageException("manifest signature verification failed");
        }

        var manifest = JsonSerializer.Deserialize<UpdateManifest>(manifestBytes, ManifestJsonOptions)
            ?? throw new PackageException("manifest is empty");
        ManifestValidator.Validate(manifest);
        if (currentState is not null)
        {
            ManifestValidator.ValidateForCurrentState(
                manifest,
                currentState.ProductVersion,
                currentState.ReleaseSequence,
                updaterVersion);
        }

        var sumsEnvelope = SignatureEnvelopeParser.ParseRaw(sumsSigBytes, "SHA256SUMS");
        var sumsKey = keyRing.GetKey(sumsEnvelope.KeyId, "sums");
        if (!VerifyEnvelopeSignature(sumsEnvelope.Signature, sumsKey.PublicKey, sumsBytes))
        {
            throw new PackageException("SHA256SUMS signature verification failed");
        }

        var sums = ParseSums(sumsBytes);
        var expected = BuildExpectedFiles(manifest, sums, manifestBytes, manifestSigBytes);

        var extractRoot = Path.Combine(
            Path.GetFullPath(workDirectory),
            "extract-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(extractRoot);

        try
        {
            var actual = ExtractAndHash(entries, extractRoot);
            CompareFileSets(expected, actual);
            CompareSums(expected, actual);
            CompareManifestHashes(manifest, actual);

            return new VerifiedPackage
            {
                PackagePath = Path.GetFullPath(packagePath),
                PackageSha256 = packageSha256,
                ExtractedDirectory = extractRoot,
                Manifest = manifest,
                ManifestSha256 = Convert.ToHexString(SHA256.HashData(manifestBytes)).ToLowerInvariant(),
                ManifestKeyId = manifestEnvelope.KeyId,
                Sha256SumsKeyId = sumsEnvelope.KeyId,
                Sha256SumsSha256 = Convert.ToHexString(SHA256.HashData(sumsBytes)).ToLowerInvariant(),
            };
        }
        catch
        {
            TryDelete(extractRoot);
            throw;
        }
    }

    private static Dictionary<string, ZipArchiveEntry> ValidateEntries(ZipArchive archive, long archiveLength)
    {
        if (archive.Entries.Count > PackageLimits.MaxZipEntries)
        {
            throw new PackageException("archive exceeds maxEntries");
        }

        var entries = new Dictionary<string, ZipArchiveEntry>(StringComparer.Ordinal);
        var fileNamesCaseInsensitive = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        long totalUncompressed = 0;
        foreach (var entry in archive.Entries)
        {
            var name = entry.FullName.Replace('\\', '/');
            if (!string.Equals(name, entry.FullName, StringComparison.Ordinal))
            {
                throw new PackageException($"backslash in zip entry: {entry.FullName}");
            }

            if (name.StartsWith("/", StringComparison.Ordinal) || name.Contains("..", StringComparison.Ordinal))
            {
                throw new PackageException($"unsafe zip entry: {entry.FullName}");
            }

            if (entry.Name.Length == 0)
            {
                ValidateDirectoryEntry(name);
                continue;
            }

            PathPolicy.ValidatePackagePath(name);
            if (!fileNamesCaseInsensitive.Add(name))
            {
                throw new PackageException($"duplicate zip entry: {name}");
            }

            entries.Add(name, entry);

            if (entry.Length < 0 || entry.Length > PackageLimits.MaxSingleFileUncompressedBytes)
            {
                throw new PackageException($"entry exceeds maxSingleFileUncompressedBytes: {name}");
            }

            totalUncompressed = checked(totalUncompressed + entry.Length);
            if (totalUncompressed > PackageLimits.MaxTotalUncompressedBytes)
            {
                throw new PackageException("archive exceeds maxTotalUncompressedBytes");
            }

            if (entry.CompressedLength == 0 && entry.Length > 0)
            {
                throw new PackageException($"entry has zero compressed length: {name}");
            }

            if (entry.Length >= 1024 * 1024 && entry.CompressedLength > 0
                && (double)entry.Length / entry.CompressedLength > PackageLimits.MaxCompressionRatio)
            {
                throw new PackageException($"entry compression ratio exceeds limit: {name}");
            }
        }

        if (archiveLength <= 0 || (double)totalUncompressed / archiveLength > PackageLimits.MaxCompressionRatio)
        {
            throw new PackageException("archive total compression ratio exceeds limit");
        }

        return entries;
    }

    private static void ValidateDirectoryEntry(string name)
    {
        if (!name.EndsWith("/", StringComparison.Ordinal))
        {
            throw new PackageException($"invalid directory entry: {name}");
        }

        var trimmed = name.TrimEnd('/');
        if (trimmed.Length == 0)
        {
            throw new PackageException("empty directory entry");
        }

        if (string.Equals(trimmed, "payload", StringComparison.Ordinal))
        {
            return;
        }

        if (!trimmed.StartsWith("payload/", StringComparison.Ordinal))
        {
            throw new PackageException($"directory outside payload/: {name}");
        }

        var target = trimmed["payload/".Length..];
        var segments = target.Split('/');
        if (segments.Length == 0 || Array.IndexOf(PathPolicy.AllowedRoots, segments[0]) < 0)
        {
            throw new PackageException($"unsafe payload directory: {name}");
        }

        foreach (var segment in segments)
        {
            if (segment.Length == 0 || segment is "." or ".." || segment.Contains(':'))
            {
                throw new PackageException($"unsafe payload directory segment: {name}");
            }
        }
    }

    private static byte[] ReadRequiredEntry(
        IReadOnlyDictionary<string, ZipArchiveEntry> entries,
        string name,
        long maxBytes)
    {
        if (!entries.TryGetValue(name, out var entry) || entry.Name.Length == 0)
        {
            throw new PackageException($"required package file is missing: {name}");
        }

        if (entry.Length < 0 || entry.Length > maxBytes)
        {
            throw new PackageException($"required package file exceeds limit: {name}");
        }

        using var stream = entry.Open();
        using var memory = new MemoryStream((int)Math.Min(entry.Length, int.MaxValue));
        var buffer = new byte[64 * 1024];
        long total = 0;
        while (true)
        {
            var read = stream.Read(buffer, 0, buffer.Length);
            if (read == 0)
            {
                break;
            }

            total += read;
            if (total > maxBytes)
            {
                throw new PackageException($"required package file exceeds limit while reading: {name}");
            }

            memory.Write(buffer, 0, read);
        }

        if (total != entry.Length)
        {
            throw new PackageException($"zip entry length mismatch: {name}");
        }

        return memory.ToArray();
    }

    private static Dictionary<string, FileRecord> ExtractAndHash(
        IReadOnlyDictionary<string, ZipArchiveEntry> entries,
        string extractRoot)
    {
        var actual = new Dictionary<string, FileRecord>(StringComparer.Ordinal);
        foreach (var (name, entry) in entries)
        {
            if (entry.Name.Length == 0)
            {
                continue;
            }

            var target = ResolvePackagePath(extractRoot, name);
            var parent = Path.GetDirectoryName(target);
            if (!string.IsNullOrEmpty(parent))
            {
                Directory.CreateDirectory(parent);
            }

            using var input = entry.Open();
            using var output = new FileStream(target, FileMode.CreateNew, FileAccess.Write, FileShare.None);
            using var hash = IncrementalHash.CreateHash(HashAlgorithmName.SHA256);
            var buffer = new byte[64 * 1024];
            long total = 0;
            while (true)
            {
                var read = input.Read(buffer, 0, buffer.Length);
                if (read == 0)
                {
                    break;
                }

                total += read;
                if (total > PackageLimits.MaxSingleFileUncompressedBytes)
                {
                    throw new PackageException($"entry exceeds uncompressed limit: {name}");
                }

                hash.AppendData(buffer, 0, read);
                output.Write(buffer, 0, read);
            }

            if (total != entry.Length)
            {
                throw new PackageException($"zip entry length mismatch during extraction: {name}");
            }

            actual.Add(name, new FileRecord(
                total,
                Convert.ToHexString(hash.GetHashAndReset()).ToLowerInvariant()));
        }

        return actual;
    }

    private static string ResolvePackagePath(string root, string packagePath)
    {
        var fullRoot = Path.GetFullPath(root);
        var fullPath = Path.GetFullPath(Path.Combine(fullRoot, packagePath.Replace('/', Path.DirectorySeparatorChar)));
        var rootWithSeparator = fullRoot.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)
            + Path.DirectorySeparatorChar;
        if (!fullPath.StartsWith(rootWithSeparator, StringComparison.OrdinalIgnoreCase))
        {
            throw new PackageException($"package path escapes extraction root: {packagePath}");
        }

        return fullPath;
    }

    private static Dictionary<string, string> ParseSums(byte[] sumsBytes)
    {
        if (sumsBytes.Length >= 3 && sumsBytes[0] == 0xEF && sumsBytes[1] == 0xBB && sumsBytes[2] == 0xBF)
        {
            throw new PackageException("SHA256SUMS must be UTF-8 without BOM");
        }

        var text = new UTF8Encoding(false, true).GetString(sumsBytes);
        var sums = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach (var rawLine in text.Split('\n'))
        {
            var line = rawLine.TrimEnd('\r');
            if (line.Length == 0)
            {
                continue;
            }

            if (line.Length < 67 || line[64] != ' ' || line[65] != ' ')
            {
                throw new PackageException($"invalid SHA256SUMS line: {line}");
            }

            var hash = line[..64];
            var path = line[66..];
            if (!hash.All(c => c is >= '0' and <= '9' or >= 'a' and <= 'f'))
            {
                throw new PackageException($"invalid SHA256SUMS hash: {hash}");
            }

            PathPolicy.ValidatePackagePath(path);
            if (!sums.TryAdd(path, hash))
            {
                throw new PackageException($"duplicate SHA256SUMS path: {path}");
            }
        }

        return sums;
    }

    private static Dictionary<string, FileRecord> BuildExpectedFiles(
        UpdateManifest manifest,
        IReadOnlyDictionary<string, string> sums,
        byte[] manifestBytes,
        byte[] manifestSigBytes)
    {
        var expected = new Dictionary<string, FileRecord>(StringComparer.Ordinal);
        foreach (var file in manifest.Payload)
        {
            var path = PathPolicy.ToPackagePath(file.Path);
            expected.Add(path, new FileRecord(file.Size, file.Sha256));
        }

        expected.Add("manifest.json", new FileRecord(
            manifestBytes.Length,
            Convert.ToHexString(SHA256.HashData(manifestBytes)).ToLowerInvariant()));
        expected.Add("manifest.sig", new FileRecord(
            manifestSigBytes.Length,
            Convert.ToHexString(SHA256.HashData(manifestSigBytes)).ToLowerInvariant()));

        var expectedSumsPaths = expected.Keys.ToHashSet(StringComparer.Ordinal);
        if (!expectedSumsPaths.SetEquals(sums.Keys))
        {
            var missing = expectedSumsPaths.Except(sums.Keys).OrderBy(x => x).ToList();
            var extra = sums.Keys.Except(expectedSumsPaths).OrderBy(x => x).ToList();
            throw new PackageException(
                $"SHA256SUMS file set mismatch; missing=[{string.Join(",", missing)}] extra=[{string.Join(",", extra)}]");
        }

        if (sums.ContainsKey("SHA256SUMS") || sums.ContainsKey("SHA256SUMS.sig"))
        {
            throw new PackageException("SHA256SUMS must not include itself or its signature");
        }

        foreach (var (path, hash) in sums)
        {
            if (!expected.TryGetValue(path, out var record)
                || !string.Equals(record.Sha256, hash, StringComparison.Ordinal))
            {
                throw new PackageException($"SHA256SUMS hash does not match expected file: {path}");
            }
        }

        return expected;
    }

    private static void CompareFileSets(
        IReadOnlyDictionary<string, FileRecord> expected,
        IReadOnlyDictionary<string, FileRecord> actual)
    {
        var allowed = expected.Keys.Concat(AllowedMetadataFiles).ToHashSet(StringComparer.Ordinal);
        if (!allowed.SetEquals(actual.Keys))
        {
            var missing = allowed.Except(actual.Keys).OrderBy(x => x).ToList();
            var extra = actual.Keys.Except(allowed).OrderBy(x => x).ToList();
            throw new PackageException(
                $"package file set mismatch; missing=[{string.Join(",", missing)}] extra=[{string.Join(",", extra)}]");
        }
    }

    private static void CompareSums(
        IReadOnlyDictionary<string, FileRecord> expected,
        IReadOnlyDictionary<string, FileRecord> actual)
    {
        foreach (var (path, record) in expected)
        {
            if (!actual.TryGetValue(path, out var actualRecord))
            {
                throw new PackageException($"file missing after extraction: {path}");
            }

            if (actualRecord.Size != record.Size || !string.Equals(actualRecord.Sha256, record.Sha256, StringComparison.Ordinal))
            {
                throw new PackageException($"file integrity mismatch: {path}");
            }
        }
    }

    private static void CompareManifestHashes(UpdateManifest manifest, IReadOnlyDictionary<string, FileRecord> actual)
    {
        foreach (var file in manifest.Payload)
        {
            var path = PathPolicy.ToPackagePath(file.Path);
            if (!actual.TryGetValue(path, out var record)
                || record.Size != file.Size
                || !string.Equals(record.Sha256, file.Sha256, StringComparison.Ordinal))
            {
                throw new PackageException($"manifest payload mismatch: {file.Path}");
            }
        }
    }

    private static bool VerifyEnvelopeSignature(string base64Signature, byte[] publicKey, byte[] message)
    {
        byte[] signature;
        try
        {
            signature = Convert.FromBase64String(base64Signature);
        }
        catch (FormatException)
        {
            return false;
        }

        return Ed25519Crypto.Verify(publicKey, message, signature);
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

    private sealed record FileRecord(long Size, string Sha256);
}

public sealed class PackageException : Exception
{
    public PackageException(string message)
        : base(message)
    {
    }
}
