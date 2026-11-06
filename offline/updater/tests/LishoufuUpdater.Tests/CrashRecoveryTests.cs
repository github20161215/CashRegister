using System.Diagnostics;
using System.Text;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Package;
using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class CrashRecoveryTests
{
    [Fact]
    public void JournalSurvivesKillDuringAtomicReplaceLoop()
    {
        var root = NewTempDirectory();
        Process? child = null;
        try
        {
            var marker = Path.Combine(root, "journal-ready.flag");
            child = StartHarness("journal-kill", "--data-root", root, "--marker", marker);
            WaitForMarker(child, marker);
            Thread.Sleep(250);
            Kill(child);

            var store = new JournalStore(root);
            var top = store.ReadTop();
            Assert.True(top.PhaseSeq >= 2, "kill happened before the journal replacement loop began");
            Assert.StartsWith("phase-", top.Phase, StringComparison.Ordinal);
            Assert.NotNull(store.ReadFiles());
            Assert.NotNull(store.ReadMigrations());
        }
        finally
        {
            Kill(child);
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void FileTransactionRecoversAfterKillAndRestoresBeforeImages()
    {
        var root = NewTempDirectory();
        Process? child = null;
        try
        {
            var installRoot = Path.Combine(root, "install");
            var dataRoot = Path.Combine(root, "data");
            var source = Path.Combine(root, "source");
            Write(installRoot, "server/backend/app.php", "old-app");
            Write(installRoot, "web/h5/index.html", "old-web");
            Write(source, "server/backend/app.php", "new-app");
            Write(source, "web/h5/index.html", "new-web");

            var (manifestKey, sumsKey) = Ed25519Crypto.GenerateKeyPair();
            var result = PackageBuilder.Build(new PackageBuildOptions(
                SourceRoot: source,
                OutputPackage: Path.Combine(root, "package.zip"),
                ManifestPrivateKey: manifestKey,
                ManifestKeyId: "test-manifest",
                Sha256SumsPrivateKey: sumsKey,
                Sha256SumsKeyId: "test-sums",
                BaseVersion: "2026.10.31.1",
                TargetVersion: "2026.11.01.1",
                ReleaseSequence: 2,
                MinUpdaterVersion: "1.0.0",
                WorkDirectory: Path.Combine(root, "build")));
            var keyRingPath = Path.Combine(root, "key-ring.json");
            File.WriteAllText(
                keyRingPath,
                PackageBuilder.SerializeKeyRing(result.KeyRing),
                new UTF8Encoding(false));

            var marker = Path.Combine(root, "file-ready.flag");
            child = StartHarness(
                "file-kill",
                "--package", result.PackagePath,
                "--key-ring", keyRingPath,
                "--install-root", installRoot,
                "--data-root", dataRoot,
                "--extract-root", Path.Combine(root, "extract"),
                "--marker", marker);
            WaitForMarker(child, marker);
            Kill(child);

            var journals = new JournalStore(dataRoot);
            var top = journals.ReadTop();
            Assert.Equal("files", top.Phase);
            Assert.True(
                journals.ReadFiles().Entries.Any(e => e.State is "pending" or "committed"),
                "child did not commit an entry before kill");

            var transaction = new FileTransaction(installRoot, dataRoot, "run-kill-file", journals);
            transaction.Recover(top);

            Assert.Equal("old-app", File.ReadAllText(Path.Combine(installRoot, "server", "backend", "app.php")));
            Assert.Equal("old-web", File.ReadAllText(Path.Combine(installRoot, "web", "h5", "index.html")));
            Assert.Equal("rolled-back", journals.ReadTop().Phase);
            Assert.All(journals.ReadFiles().Entries, entry => Assert.Equal("rolledBack", entry.State));
        }
        finally
        {
            Kill(child);
            Directory.Delete(root, recursive: true);
        }
    }

    private static Process StartHarness(params string[] arguments)
    {
        var harnessDirectory = Path.Combine(AppContext.BaseDirectory, "crash-harness");
        var appHost = Path.Combine(harnessDirectory, "LishoufuUpdater.CrashHarness.exe");
        var assembly = Path.Combine(harnessDirectory, "LishoufuUpdater.CrashHarness.dll");
        var psi = new ProcessStartInfo
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };

        if (File.Exists(appHost))
        {
            psi.FileName = Path.GetFullPath(appHost);
        }
        else
        {
            psi.FileName = FindDotNetHost();
            psi.ArgumentList.Add(Path.GetFullPath(assembly));
        }

        foreach (var argument in arguments)
        {
            psi.ArgumentList.Add(argument);
        }

        return Process.Start(psi)
            ?? throw new InvalidOperationException("cannot start crash harness");
    }

    private static string FindDotNetHost()
    {
        var fromEnvironment = Environment.GetEnvironmentVariable("DOTNET_HOST_PATH");
        if (!string.IsNullOrWhiteSpace(fromEnvironment) && Path.IsPathRooted(fromEnvironment))
        {
            return fromEnvironment;
        }

        var candidate = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
            "dotnet",
            "dotnet.exe");
        return File.Exists(candidate) ? candidate : "dotnet";
    }

    private static void WaitForMarker(Process process, string marker)
    {
        var deadline = DateTime.UtcNow.AddSeconds(30);
        while (!File.Exists(marker))
        {
            if (process.HasExited)
            {
                throw new InvalidOperationException(
                    "crash harness exited before signalling: " + process.StandardError.ReadToEnd());
            }

            if (DateTime.UtcNow > deadline)
            {
                throw new InvalidOperationException("timed out waiting for crash harness marker");
            }

            Thread.Sleep(50);
        }
    }

    private static void Kill(Process? process)
    {
        if (process is null)
        {
            return;
        }

        try
        {
            if (!process.HasExited)
            {
                process.Kill(entireProcessTree: true);
                process.WaitForExit(5000);
            }
        }
        catch
        {
            // Best effort in test cleanup.
        }
    }

    private static void Write(string root, string relativePath, string content)
    {
        var path = Path.Combine(root, relativePath.Replace('/', Path.DirectorySeparatorChar));
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        File.WriteAllText(path, content, new UTF8Encoding(false));
    }

    private static string NewTempDirectory()
    {
        var path = Path.Combine(Path.GetTempPath(), "lishoufu-off07-crash-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(path);
        return path;
    }
}
