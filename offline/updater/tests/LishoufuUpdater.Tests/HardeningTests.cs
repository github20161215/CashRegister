using System.Buffers.Binary;
using System.Diagnostics;
using System.IO.Compression;
using System.Security.Cryptography;
using Lishoufu.Updater.Core.Backup;
using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Model;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Platform;
using Lishoufu.Updater.Core.Validation;
using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class HardeningTests
{
    [Fact]
    public void PathPolicyRejectsAdsTrailingReservedAndEmptySegments()
    {
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/file.txt:stream"));
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/foo."));
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/foo "));
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/CON"));
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/a//b"));
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/a/"));
        Assert.Throws<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/./a"));
    }

    [Fact]
    public void ManifestRejectsCaseInsensitiveDuplicatePaths()
    {
        var manifest = new UpdateManifest
        {
            SchemaVersion = 1,
            Product = ManifestValidator.Product,
            Platform = ManifestValidator.Platform,
            ReleaseSequence = 2,
            BaseVersions = new List<string> { "2026.10.31.1" },
            TargetVersion = "2026.11.01.1",
            MinUpdaterVersion = "1.0.0",
            Payload = new List<ManifestFile>
            {
                new() { Path = "server/Backend/A.php", Size = 1, Sha256 = new string('a', 64), Kind = "asset" },
                new() { Path = "server/backend/a.php", Size = 1, Sha256 = new string('b', 64), Kind = "asset" },
            },
        };
        Assert.Throws<ManifestValidationException>(() => ManifestValidator.Validate(manifest));
    }

    [Fact]
    public void ManifestRejectsUnlistedMigrationSql()
    {
        var manifest = new UpdateManifest
        {
            SchemaVersion = 1,
            Product = ManifestValidator.Product,
            Platform = ManifestValidator.Platform,
            ReleaseSequence = 2,
            BaseVersions = new List<string> { "2026.10.31.1" },
            TargetVersion = "2026.11.01.1",
            MinUpdaterVersion = "1.0.0",
            Payload = new List<ManifestFile>
            {
                new()
                {
                    Path = "server/migrations/20261101_01_orphan.sql",
                    Size = 1,
                    Sha256 = new string('a', 64),
                    Kind = "sql",
                },
            },
        };
        Assert.Throws<ManifestValidationException>(() => ManifestValidator.Validate(manifest));
    }

    [Fact]
    public void Zip64LocatorIsRejected()
    {
        var eocd = new byte[22];
        BinaryPrimitives.WriteUInt32LittleEndian(eocd.AsSpan(0, 4), 0x06054b50);
        var locator = new byte[20];
        BinaryPrimitives.WriteUInt32LittleEndian(locator.AsSpan(0, 4), 0x07064b50);
        var bytes = locator.Concat(eocd).ToArray();
        Assert.Throws<PackageException>(() => Zip64Guard.RejectIfZip64(new MemoryStream(bytes)));
    }

    [Fact]
    public void ReparsePointInTargetPathIsRejected()
    {
        var root = NewTempDirectory();
        try
        {
            var parent = Path.Combine(root, "server", "link");
            Directory.CreateDirectory(parent);
            var target = Path.Combine(parent, "file.txt");
            Assert.Throws<FileTransactionException>(() => FileTransaction.EnsureNoReparse(
                root,
                target,
                path => string.Equals(path, parent, StringComparison.OrdinalIgnoreCase)
                    ? FileAttributes.Directory | FileAttributes.ReparsePoint
                    : File.GetAttributes(path)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void RealJunctionInTargetPathIsRejected()
    {
        var root = NewTempDirectory();
        var link = Path.Combine(root, "install", "junction");
        try
        {
            var install = Path.Combine(root, "install");
            var outside = Path.Combine(root, "outside");
            Directory.CreateDirectory(install);
            Directory.CreateDirectory(outside);
            CreateJunction(link, outside);
            Assert.True((File.GetAttributes(link) & FileAttributes.ReparsePoint) != 0);

            Assert.Throws<FileTransactionException>(() => FileTransaction.EnsureNoReparse(
                install,
                Path.Combine(link, "file.txt")));
        }
        finally
        {
            if (Directory.Exists(link))
            {
                Directory.Delete(link);
            }

            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void TruncatedZipIsRejected()
    {
        var root = NewTempDirectory();
        try
        {
            var zipPath = Path.Combine(root, "truncated.zip");
            using (var stream = File.Create(zipPath))
            using (var archive = new ZipArchive(stream, ZipArchiveMode.Create))
            {
                var entry = archive.CreateEntry("payload/server/a.txt");
                using var writer = new StreamWriter(entry.Open());
                writer.Write("x");
            }

            var bytes = File.ReadAllBytes(zipPath);
            File.WriteAllBytes(zipPath, bytes[..^10]);
            Assert.Throws<PackageException>(() => PackageVerifier.Verify(
                zipPath,
                new Core.Crypto.UpdateKeyRing
                {
                    SchemaVersion = 1,
                    Keys = new List<Core.Crypto.UpdateKey>(),
                },
                Path.Combine(root, "extract"),
                "1.0.0"));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void Ed25519RejectsTamperedMessageAndWrongKey()
    {
        var (privateKey, publicKey) = Lishoufu.Updater.Core.Crypto.Ed25519Crypto.GenerateKeyPair();
        var message = System.Text.Encoding.UTF8.GetBytes("signed manifest");
        var signature = Lishoufu.Updater.Core.Crypto.Ed25519Crypto.Sign(privateKey, message);
        Assert.True(Lishoufu.Updater.Core.Crypto.Ed25519Crypto.Verify(publicKey, message, signature));
        var tampered = (byte[])message.Clone();
        tampered[0] ^= 0x01;
        Assert.False(Lishoufu.Updater.Core.Crypto.Ed25519Crypto.Verify(publicKey, tampered, signature));
        var (_, otherPublicKey) = Lishoufu.Updater.Core.Crypto.Ed25519Crypto.GenerateKeyPair();
        Assert.False(Lishoufu.Updater.Core.Crypto.Ed25519Crypto.Verify(otherPublicKey, message, signature));
    }

    [Fact]
    public void CorruptCentralDirectoryIsRejected()
    {
        var root = NewTempDirectory();
        try
        {
            var zipPath = Path.Combine(root, "corrupt-central.zip");
            using (var stream = File.Create(zipPath))
            using (var archive = new ZipArchive(stream, ZipArchiveMode.Create))
            {
                var entry = archive.CreateEntry("payload/server/a.txt");
                using var writer = new StreamWriter(entry.Open());
                writer.Write("x");
            }

            var bytes = File.ReadAllBytes(zipPath);
            var eocd = -1;
            for (var i = bytes.Length - 22; i >= 0; i--)
            {
                if (BinaryPrimitives.ReadUInt32LittleEndian(bytes.AsSpan(i, 4)) == 0x06054b50)
                {
                    eocd = i;
                    break;
                }
            }

            Assert.True(eocd >= 0, "test zip has no EOCD");
            BinaryPrimitives.WriteUInt32LittleEndian(bytes.AsSpan(eocd + 16, 4), 0xFFFFFFF0);
            File.WriteAllBytes(zipPath, bytes);

            var exception = Record.Exception(() => PackageVerifier.Verify(
                zipPath,
                new Core.Crypto.UpdateKeyRing
                {
                    SchemaVersion = 1,
                    Keys = new List<Core.Crypto.UpdateKey>(),
                },
                Path.Combine(root, "extract"),
                "1.0.0"));
            Assert.NotNull(exception);
            Assert.True(
                exception is PackageException or InvalidDataException,
                "unexpected exception: " + exception);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void PowerShellExecutableMustBeAbsoluteAndSystemToolsAreRooted()
    {
        var root = NewTempDirectory();
        try
        {
            var script = Path.Combine(root, "allowed.ps1");
            File.WriteAllText(script, "param()");
            Assert.Throws<BackupInvocationException>(() =>
                new PowerShellBackupInvoker(script, root, new[] { "allowed.ps1" }, "powershell.exe"));

            Assert.True(Path.IsPathRooted(SystemToolPaths.WindowsPowerShell));
            Assert.True(Path.IsPathRooted(SystemToolPaths.Icacls));
            Assert.True(File.Exists(SystemToolPaths.WindowsPowerShell));
            Assert.True(File.Exists(SystemToolPaths.Icacls));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void BackupScriptPathMustBeInsideRootAndAllowlisted()
    {
        var root = NewTempDirectory();
        try
        {
            var inside = Path.Combine(root, "allowed.ps1");
            File.WriteAllText(inside, "param()");
            var outside = Path.Combine(Path.GetTempPath(), "off07-outside-" + Guid.NewGuid().ToString("N") + ".ps1");
            File.WriteAllText(outside, "param()");
            try
            {
                Assert.Throws<BackupInvocationException>(() =>
                    new PowerShellBackupInvoker(outside, root, new[] { "allowed.ps1" }));
                Assert.Throws<BackupInvocationException>(() =>
                    new PowerShellBackupInvoker(inside, root, new[] { "other.ps1" }));
            }
            finally
            {
                File.Delete(outside);
            }
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void JournalRecordsAndVerifiesChildHashes()
    {
        var root = NewTempDirectory();
        try
        {
            var store = new JournalStore(root);
            const string runId = "run-hash";
            var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
            store.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 1 },
                new MigrationJournal { RunId = runId, PhaseSeq = 1 });

            var read = store.ReadTop();
            Assert.Equal(Sha256File(store.FilesPath), read.FilesJournalSha256);
            Assert.Equal(Sha256File(store.MigrationsPath), read.MigrationsJournalSha256);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void JournalDetectsChildChangedWithoutTopUpdate()
    {
        var root = NewTempDirectory();
        try
        {
            var store = new JournalStore(root);
            const string runId = "run-child-change";
            var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
            store.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 1 },
                new MigrationJournal { RunId = runId, PhaseSeq = 1 });
            store.WriteFiles(new FileJournal
            {
                RunId = runId,
                PhaseSeq = 1,
                Entries = new List<FileJournalEntry>
                {
                    new()
                    {
                        Seq = 1,
                        Op = "replace",
                        Path = "server/a",
                        Target = "C:\\x",
                        RollbackPath = "C:\\y",
                        State = "planned",
                    },
                },
            });
            Assert.Throws<JournalException>(() => store.ReadTop());
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    private static void CreateJunction(string link, string target)
    {
        var psi = new ProcessStartInfo(Path.Combine(Environment.SystemDirectory, "cmd.exe"))
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };
        psi.ArgumentList.Add("/d");
        psi.ArgumentList.Add("/c");
        psi.ArgumentList.Add("mklink");
        psi.ArgumentList.Add("/J");
        psi.ArgumentList.Add(link);
        psi.ArgumentList.Add(target);
        using var process = Process.Start(psi)
            ?? throw new InvalidOperationException("cannot start cmd.exe for junction test");
        var stdout = process.StandardOutput.ReadToEnd();
        var stderr = process.StandardError.ReadToEnd();
        process.WaitForExit(30_000);
        Assert.True(process.ExitCode == 0, "mklink failed: " + stdout + stderr);
    }

    private static string Sha256File(string path)
        => Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(path))).ToLowerInvariant();

    private static string NewTempDirectory()
    {
        var path = Path.Combine(Path.GetTempPath(), "lishoufu-off07-hardening-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(path);
        return path;
    }
}
