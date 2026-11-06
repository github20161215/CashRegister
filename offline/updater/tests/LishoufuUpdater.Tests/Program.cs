using System.IO.Compression;
using System.Net;
using System.Net.Sockets;
using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Backup;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Health;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Json;
using Lishoufu.Updater.Core.Locks;
using Lishoufu.Updater.Core.Model;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Recovery;
using Lishoufu.Updater.Core.Services;
using Lishoufu.Updater.Core.State;
using Lishoufu.Updater.Core.Validation;

namespace Lishoufu.Updater.Tests;

internal static class Program
{
    private static int _passed;
    private static readonly List<string> Failures = new();

    public static IReadOnlyList<string> RunAll()
    {
        _passed = 0;
        Failures.Clear();
        Run("jcs sorts keys and is compact", TestJcsSorting);
        Run("jcs rejects duplicate keys", TestJcsDuplicateKeys);
        Run("jcs formats finite floating-point numbers", TestJcsFloat);
        Run("jcs rejects BOM", TestJcsBom);
        Run("ed25519 sign/verify", TestEd25519);
        Run("path policy rejects traversal and unsafe roots", TestPathPolicy);
        Run("manifest validation rejects unsafe path", TestManifestUnsafePath);
        Run("fastcgi builder matches golden request", TestFastCgiGolden);
        Run("fastcgi parser reassembles multiple stdout records", TestFastCgiParser);
        Run("http health probe accepts pong", TestHttpHealthProbe);
        Run("offline.env parses loopback database and quoted values", TestOfflineEnv);
        Run("backup invoker validates container hash and mode", TestBackupInvoker);
        Run("package build/verify end-to-end", TestPackageBuildVerify);
        Run("package verifier enforces current state", TestPackageState);
        Run("package verifier rejects tampered payload", TestTamperedPayload);
        Run("package verifier rejects zip slip", TestZipSlip);
        Run("installation state save/load and conflict fail-closed", TestInstallationState);
        Run("upgrade locks are exclusive", TestLocks);
        Run("journal create/read/update keeps prev", TestJournal);
        Run("file transaction applies replacements and deletions", TestFileTransactionApply);
        Run("file transaction rolls back on post-commit failure", TestFileTransactionRollback);
        Run("file journal recovery restores before image", TestFileJournalRecover);
        Run("service orchestrator stops and starts in fixed order", TestServiceOrchestrator);
        Run("service orchestrator stops started services on readiness failure", TestServiceReadinessFailure);
        Run("recovery gate returns without journal", TestRecoveryGateNoJournal);
        Run("recovery gate recovers files then starts original services", TestRecoveryGateRecovery);

        Console.WriteLine($"PASS={_passed} FAIL={Failures.Count}");
        if (Failures.Count > 0)
        {
            foreach (var failure in Failures)
            {
                Console.Error.WriteLine(failure);
            }
        }

        return Failures;
    }

    private static void Run(string name, Action test)
    {
        try
        {
            test();
            _passed++;
            Console.WriteLine($"PASS {name}");
        }
        catch (Exception ex)
        {
            Failures.Add($"FAIL {name}: {ex.GetType().Name}: {ex.Message}\n{ex}");
            Console.WriteLine($"FAIL {name}");
        }
    }

    private static void TestJcsSorting()
    {
        var actual = Encoding.UTF8.GetString(JcsCanonicalizer.Canonicalize(
            Encoding.UTF8.GetBytes("{\"b\":2,\"a\":1,\"nested\":{\"z\":true,\"a\":null}}")));
        AssertEqual("{\"a\":1,\"b\":2,\"nested\":{\"a\":null,\"z\":true}}", actual);
    }

    private static void TestJcsDuplicateKeys()
    {
        AssertThrows<JcsException>(() => JcsCanonicalizer.Canonicalize(
            Encoding.UTF8.GetBytes("{\"a\":1,\"a\":2}")));
    }

    private static void TestJcsFloat()
    {
        var actual = Encoding.UTF8.GetString(JcsCanonicalizer.Canonicalize(
            Encoding.UTF8.GetBytes("{\"a\":1.5,\"b\":1e30,\"c\":1e-6,\"d\":1e-7}")));
        AssertEqual("{\"a\":1.5,\"b\":1e+30,\"c\":0.000001,\"d\":1e-7}", actual);
    }

    private static void TestJcsBom()
    {
        var bytes = new byte[] { 0xEF, 0xBB, 0xBF, (byte)'{', (byte)'}' };
        AssertThrows<JcsException>(() => JcsCanonicalizer.Canonicalize(bytes));
    }

    private static void TestEd25519()
    {
        var (privateKey, publicKey) = Ed25519Crypto.GenerateKeyPair();
        var message = Encoding.UTF8.GetBytes("lishoufu");
        var signature = Ed25519Crypto.Sign(privateKey, message);
        Assert(Ed25519Crypto.Verify(publicKey, message, signature), "valid signature rejected");
        signature[0] ^= 0x01;
        Assert(!Ed25519Crypto.Verify(publicKey, message, signature), "tampered signature accepted");
        AssertEqual(Convert.ToHexString(publicKey), Convert.ToHexString(Ed25519Crypto.GetPublicKey(privateKey)));
    }

    private static void TestPathPolicy()
    {
        AssertThrows<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/../evil.txt"));
        AssertThrows<PathPolicyException>(() => PathPolicy.ValidateTargetPath("../server/evil.txt"));
        AssertThrows<PathPolicyException>(() => PathPolicy.ValidateTargetPath("data/evil.txt"));
        AssertThrows<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server/CON.txt"));
        AssertThrows<PathPolicyException>(() => PathPolicy.ValidateTargetPath("server\\evil.txt"));
        PathPolicy.ValidateTargetPath("server/backend/app.php");
        PathPolicy.ValidatePackagePath("payload/server/backend/app.php");
    }

    private static void TestManifestUnsafePath()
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
                    Path = "data/evil.txt",
                    Size = 1,
                    Sha256 = new string('a', 64),
                    Kind = "asset",
                },
            },
        };

        AssertThrows<PathPolicyException>(() => ManifestValidator.Validate(manifest));
    }

    private static void TestFastCgiGolden()
    {
        var golden = File.ReadAllText(
            Path.Combine(AppContext.BaseDirectory, "testdata", "fastcgi-golden.hex")).Trim();
        var request = FastCgiHealthRequest.Build(FastCgiHealthRequest.DefaultInstallRoot);
        AssertEqual(539, request.Length);
        AssertEqual(golden.ToLowerInvariant(), Convert.ToHexString(request).ToLowerInvariant());
    }

    private static void TestFastCgiParser()
    {
        var headers = Encoding.ASCII.GetBytes("Status: 200 OK" + (char)10 + "Content-Type: application/json" + (char)10 + (char)10);
        var bodyPart1 = Encoding.UTF8.GetBytes("{\"success\":true,\"message\":");
        var bodyPart2 = Encoding.UTF8.GetBytes("\"pong\",\"app\":\"test\"}");
        var records = new List<byte>();
        records.AddRange(FastCgiRecord(6, headers));
        records.AddRange(FastCgiRecord(6, bodyPart1));
        records.AddRange(FastCgiRecord(6, bodyPart2));
        records.AddRange(FastCgiRecord(3, new byte[8]));
        var parsed = FastCgiResponseParser.Parse(records.ToArray());
        AssertEqual(200, parsed.HttpStatus);
        Assert(parsed.JsonSuccess, "JSON success not parsed");
        AssertEqual("pong", parsed.JsonMessage);
        AssertEqual(0u, parsed.AppStatus);
        AssertEqual(0u, parsed.ProtocolStatus);
    }

    private static byte[] FastCgiRecord(byte type, byte[] body)
    {
        var record = new byte[8 + body.Length];
        record[0] = 1;
        record[1] = type;
        record[2] = 0;
        record[3] = 1;
        record[4] = (byte)(body.Length >> 8);
        record[5] = (byte)body.Length;
        record[6] = 0;
        record[7] = 0;
        body.CopyTo(record, 8);
        return record;
    }

    private static void TestHttpHealthProbe()
    {
        var listener = new TcpListener(IPAddress.Loopback, 0);
        listener.Start();
        try
        {
            var port = ((IPEndPoint)listener.LocalEndpoint).Port;
            var server = Task.Run(async () =>
            {
                using var client = await listener.AcceptTcpClientAsync();
                var stream = client.GetStream();
                var buffer = new byte[4096];
                var read = await stream.ReadAsync(buffer);
                Assert(read > 0, "HTTP request was empty");
                var body = Encoding.UTF8.GetBytes("{\"success\":true,\"message\":\"pong\"}");
                var header = Encoding.ASCII.GetBytes(
                    "HTTP/1.1 200 OK" + (char)13 + (char)10 +
                    "Content-Type: application/json" + (char)13 + (char)10 +
                    "Content-Length: " + body.Length + (char)13 + (char)10 +
                    "Connection: close" + (char)13 + (char)10 + (char)13 + (char)10);
                await stream.WriteAsync(header);
                await stream.WriteAsync(body);
            });
            var result = HttpHealthProbe.ProbeAsync(
                new Uri($"http://127.0.0.1:{port}/index.php?r=tblgoods/ping"),
                requirePong: true,
                timeout: TimeSpan.FromSeconds(3)).GetAwaiter().GetResult();
            server.GetAwaiter().GetResult();
            Assert(result.Success, "HTTP health probe failed");
            AssertEqual("pong", result.Message);
        }
        finally
        {
            listener.Stop();
        }
    }

    private static void TestOfflineEnv()
    {
        var q = ((char)34).ToString();
        var nl = ((char)10).ToString();
        var text = string.Join(nl, new[]
        {
            "DB_DSN=" + q + "mysql:host=127.0.0.1;port=3306;dbname=Shop;charset=utf8mb4" + q,
            "DB_USER=" + q + "app-user" + q,
            "DB_PASS=" + q + "p;ass" + q,
        });
        var env = OfflineEnv.Parse(text);
        AssertEqual("127.0.0.1", env.Database.Host);
        AssertEqual(3306, env.Database.Port);
        AssertEqual("Shop", env.Database.Database);
        AssertEqual("app-user", env.Database.User);
        AssertEqual("p;ass", env.Database.Password);
        var bad = string.Join(nl, new[]
        {
            "DB_DSN=" + q + "mysql:host=example.com;port=3306;dbname=Shop" + q,
            "DB_USER=" + q + "u" + q,
            "DB_PASS=" + q + "p" + q,
        });
        AssertThrows<OfflineEnvException>(() => OfflineEnv.Parse(bad));
    }

    private static void TestBackupInvoker()
    {
        WithTempTree(root =>
        {
            var script = Path.Combine(root, "fake-backup.ps1");
            File.WriteAllText(script, """
param([string]$InstallRoot, [string]$DataRoot, [string]$Out, [switch]$Json)
[IO.File]::WriteAllText($Out, "fake-container")
$hash = [BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([IO.File]::ReadAllBytes($Out))).Replace("-", "").ToLowerInvariant()
@{ ok = $true; container = $Out; containerSha256 = $hash; mode = "portable"; files = 1; containerSize = (Get-Item -LiteralPath $Out).Length } | ConvertTo-Json -Compress
""", new UTF8Encoding(false));
            var invoker = new PowerShellBackupInvoker(script, root, new[] { "fake-backup.ps1" });
            var result = invoker.RunAsync(
                root,
                root,
                Path.Combine(root, "backup.lsfbak"),
                TimeSpan.FromSeconds(20)).GetAwaiter().GetResult();
            AssertEqual("portable", result.Mode);
            AssertEqual(1, result.Files);
            Assert(File.Exists(result.ContainerPath), "backup container missing");
        });
    }

    private static void TestPackageBuildVerify()
    {
        WithTempTree(root =>
        {
            var source = Path.Combine(root, "source");
            Write(source, "server/backend/app.php", "<?php echo 'ok';");
            Write(source, "server/migrations/20261101_01_test.sql", "ALTER TABLE tbl_test ADD COLUMN x INT;");
            Write(source, "web/h5/index.html", "<html>ok</html>");
            Write(source, "cashier/win10/app.txt", "cashier");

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
                WorkDirectory: Path.Combine(root, "build"),
                MigrationPaths: new[] { "server/migrations/20261101_01_test.sql" }));

            AssertEqual(4, result.Manifest.Payload.Count);
            AssertEqual(1, result.Manifest.Migrations.Count);
            AssertEqual("test-manifest", result.ManifestKeyId);
            AssertEqual("test-sums", result.Sha256SumsKeyId);

            using var verified = PackageVerifier.Verify(
                result.PackagePath,
                result.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0",
                new InstallationState("2026.10.31.1", 1, source, Path.Combine(root, "data")));
            AssertEqual("2026.11.01.1", verified.Manifest.TargetVersion);
            Assert(Directory.Exists(verified.ExtractedDirectory), "extracted directory missing");
            Assert(File.Exists(Path.Combine(verified.ExtractedDirectory, "payload", "server", "backend", "app.php")),
                "payload not extracted");
        });
    }

    private static void TestPackageState()
    {
        WithTempTree(root =>
        {
            var source = Path.Combine(root, "source");
            Write(source, "server/backend/app.php", "<?php echo 'ok';");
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

            AssertThrows<ManifestValidationException>(() => PackageVerifier.Verify(
                result.PackagePath,
                result.KeyRing,
                Path.Combine(root, "extract-bad"),
                "1.0.0",
                new InstallationState("2026.10.31.1", 0, source, Path.Combine(root, "data"))));
        });
    }

    private static void TestTamperedPayload()
    {
        WithTempTree(root =>
        {
            var source = Path.Combine(root, "source");
            Write(source, "server/backend/app.php", "original");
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

            var tampered = Path.Combine(root, "tampered.zip");
            File.Copy(result.PackagePath, tampered);
            ReplaceZipEntry(tampered, "payload/server/backend/app.php", Encoding.UTF8.GetBytes("tampered"));

            AssertThrows<PackageException>(() => PackageVerifier.Verify(
                tampered,
                result.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0",
                new InstallationState("2026.10.31.1", 1, source, Path.Combine(root, "data"))));
        });
    }

    private static void TestZipSlip()
    {
        WithTempTree(root =>
        {
            var zipPath = Path.Combine(root, "slip.zip");
            using (var stream = File.Create(zipPath))
            using (var archive = new ZipArchive(stream, ZipArchiveMode.Create))
            {
                var entry = archive.CreateEntry("payload/server/../evil.txt");
                using var writer = new StreamWriter(entry.Open());
                writer.Write("evil");
            }

            AssertThrows<PackageException>(() => PackageVerifier.Verify(
                zipPath,
                new UpdateKeyRing
                {
                    SchemaVersion = 1,
                    Keys = new List<UpdateKey>
                    {
                        new()
                        {
                            KeyId = "test",
                            Role = "manifest",
                            PublicKeyBase64 = Convert.ToBase64String(new byte[32]),
                            PublicKeySha256 = new string('0', 64),
                        },
                    },
                },
                Path.Combine(root, "extract"),
                "1.0.0"));
        });
    }

    private static void TestInstallationState()
    {
        WithTempTree(root =>
        {
            var installRoot = Path.Combine(root, "install");
            var dataRoot = Path.Combine(root, "data");
            Directory.CreateDirectory(Path.Combine(dataRoot, "config"));
            File.WriteAllText(
                Path.Combine(dataRoot, "config", "installation.json"),
                "{\"schemaVersion\":1,\"installationId\":\"test\",\"productVersion\":\"2026.10.31.1\"}",
                new UTF8Encoding(false));
            var store = new InstallationStateStore(dataRoot);
            store.CreateBaseline("2026.10.31.1", 1, installRoot);
            var loaded = store.Load(installRoot);
            AssertEqual("2026.10.31.1", loaded.ProductVersion);
            AssertEqual(1L, loaded.ReleaseSequence);

            store.Save(loaded with { ProductVersion = "2026.11.01.1", ReleaseSequence = 2 },
                new string('a', 64), new string('b', 64), "test-manifest", "test-sums");
            var saved = store.Load(installRoot);
            AssertEqual("2026.11.01.1", saved.ProductVersion);
            AssertEqual(2L, saved.ReleaseSequence);
            var mirror = File.ReadAllText(Path.Combine(dataRoot, "config", "installation.json"));
            Assert(mirror.Contains("2026.11.01.1", StringComparison.Ordinal), "mirror version not updated");

            File.WriteAllText(
                Path.Combine(dataRoot, "config", "installation.json"),
                "{\"schemaVersion\":1,\"productVersion\":\"2026.10.31.1\"}",
                new UTF8Encoding(false));
            AssertThrows<InstallationStateException>(() => store.Load(installRoot));
        });
    }

    private static void TestLocks()
    {
        WithTempTree(root =>
        {
            var upgradeDir = Path.Combine(root, "upgrade");
            using (var first = UpgradeControlLocks.Acquire(upgradeDir, TimeSpan.FromMilliseconds(500)))
            {
                AssertThrows<LockAcquisitionException>(() =>
                    UpgradeControlLocks.Acquire(upgradeDir, TimeSpan.FromMilliseconds(150)));
            }

            using var second = UpgradeControlLocks.Acquire(upgradeDir, TimeSpan.FromMilliseconds(500));
        });
    }

    private static void TestJournal()
    {
        WithTempTree(root =>
        {
            var store = new JournalStore(root);
            var runId = "run-20261101";
            var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
            var files = new FileJournal { RunId = runId, PhaseSeq = 1 };
            var migrations = new MigrationJournal { RunId = runId, PhaseSeq = 1 };
            store.WriteInitial(top, files, migrations);
            AssertEqual("start", store.ReadTop().Phase);
            top.Phase = "files";
            top.PhaseSeq = 2;
            store.WriteTop(top);
            AssertEqual("files", store.ReadTop().Phase);
            Assert(File.Exists(store.TopPrevPath), "top prev journal missing");
            Assert(File.Exists(store.FilesPath), "file journal missing");
            Assert(File.Exists(store.MigrationsPath), "migration journal missing");
        });
    }

    private static void TestFileTransactionApply()
    {
        WithTempTree(root =>
        {
            var installRoot = Path.Combine(root, "install");
            var dataRoot = Path.Combine(root, "data");
            var source = Path.Combine(root, "source");
            Write(installRoot, "server/backend/app.php", "old");
            Write(installRoot, "server/old.txt", "delete-me");
            Write(source, "server/backend/app.php", "new");
            Write(source, "server/new.txt", "created");
            var oldBytes = Encoding.UTF8.GetBytes("delete-me");
            var deletion = new ManifestDeletion
            {
                Path = "server/old.txt",
                Size = oldBytes.Length,
                Sha256 = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(oldBytes)).ToLowerInvariant(),
            };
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
                WorkDirectory: Path.Combine(root, "build"),
                Deletions: new[] { deletion }));
            using var verified = PackageVerifier.Verify(result.PackagePath, result.KeyRing, Path.Combine(root, "extract"), "1.0.0");
            var runId = "run-file-transaction";
            var journals = new JournalStore(dataRoot);
            var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
            journals.WriteInitial(top, new FileJournal { RunId = runId, PhaseSeq = 1 }, new MigrationJournal { RunId = runId, PhaseSeq = 1 });
            var transaction = new FileTransaction(installRoot, dataRoot, runId, journals);
            transaction.Apply(verified, top);
            AssertEqual("new", File.ReadAllText(Path.Combine(installRoot, "server", "backend", "app.php")));
            AssertEqual("created", File.ReadAllText(Path.Combine(installRoot, "server", "new.txt")));
            Assert(!File.Exists(Path.Combine(installRoot, "server", "old.txt")), "deletion was not applied");
            AssertEqual("files-done", journals.ReadTop().Phase);
            AssertEqual("committed", journals.ReadFiles().Entries.Single(e => e.Path == "server/backend/app.php").State);
            AssertEqual("committed", journals.ReadFiles().Entries.Single(e => e.Path == "server/new.txt").State);
            AssertEqual("committed", journals.ReadFiles().Entries.Single(e => e.Op == "delete").State);
        });
    }

    private static void TestFileTransactionRollback()
    {
        WithTempTree(root =>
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
            using var verified = PackageVerifier.Verify(result.PackagePath, result.KeyRing, Path.Combine(root, "extract"), "1.0.0");
            var runId = "run-file-rollback";
            var journals = new JournalStore(dataRoot);
            var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
            journals.WriteInitial(top, new FileJournal { RunId = runId, PhaseSeq = 1 }, new MigrationJournal { RunId = runId, PhaseSeq = 1 });
            var transaction = new FileTransaction(installRoot, dataRoot, runId, journals, seq =>
            {
                if (seq == 1)
                {
                    throw new InvalidOperationException("injected post-commit failure");
                }
            });

            AssertThrows<FileTransactionException>(() => transaction.Apply(verified, top));
            AssertEqual("old-app", File.ReadAllText(Path.Combine(installRoot, "server", "backend", "app.php")));
            AssertEqual("old-web", File.ReadAllText(Path.Combine(installRoot, "web", "h5", "index.html")));
            AssertEqual("rolled-back", journals.ReadTop().Phase);
            Assert(journals.ReadFiles().Entries.All(e => e.State == "rolledBack"), "journal entries not rolled back");
        });
    }

    private static void TestFileJournalRecover()
    {
        WithTempTree(root =>
        {
            var installRoot = Path.Combine(root, "install");
            var dataRoot = Path.Combine(root, "data");
            var target = Path.Combine(installRoot, "server", "backend", "app.php");
            var newBytes = Encoding.UTF8.GetBytes("new");
            Write(installRoot, "server/backend/app.php", "new");
            var oldBytes = Encoding.UTF8.GetBytes("old");
            var beforeSha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(oldBytes)).ToLowerInvariant();
            var afterSha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(newBytes)).ToLowerInvariant();
            var runId = "run-recover";
            var rollback = Path.Combine(dataRoot, "upgrade", "rollback", runId, "server", "backend", "app.php");
            Directory.CreateDirectory(Path.GetDirectoryName(rollback)!);
            File.WriteAllBytes(rollback, oldBytes);
            var journals = new JournalStore(dataRoot);
            var top = new UpgradeJournal { RunId = runId, PhaseSeq = 2, Phase = "files" };
            var files = new FileJournal
            {
                RunId = runId,
                PhaseSeq = 2,
                Entries = new List<FileJournalEntry>
                {
                    new()
                    {
                        Seq = 1,
                        Op = "replace",
                        Path = "server/backend/app.php",
                        Target = target,
                        RollbackPath = rollback,
                        BeforeExists = true,
                        BeforeSize = oldBytes.Length,
                        BeforeSha256 = beforeSha,
                        AfterSize = newBytes.Length,
                        AfterSha256 = afterSha,
                        State = "pending",
                    },
                },
            };
            journals.WriteInitial(top, files, new MigrationJournal { RunId = runId, PhaseSeq = 2 });
            var transaction = new FileTransaction(installRoot, dataRoot, runId, journals);
            transaction.Recover(top);
            AssertEqual("old", File.ReadAllText(target));
            AssertEqual("rolled-back", journals.ReadTop().Phase);
            AssertEqual("rolledBack", journals.ReadFiles().Entries[0].State);
        });
    }

    private static void TestServiceOrchestrator()
    {
        var controller = new FakeServiceController();
        foreach (var name in ServiceNames.BusinessStartOrder)
        {
            controller.States[name] = LishoufuServiceState.Running;
        }
        var orchestrator = new ServiceOrchestrator(controller, TimeSpan.FromMilliseconds(1), TimeSpan.FromSeconds(2));
        var stop = orchestrator.StopBusinessServices();
        Assert(stop.OriginallyRunning.OrderBy(x => x).SequenceEqual(ServiceNames.BusinessStartOrder.OrderBy(x => x)),
            "originally running set mismatch");
        Assert(ServiceNames.BusinessStartOrder.All(n => controller.States[n] == LishoufuServiceState.Stopped),
            "services not stopped");

        var readiness = new List<string>();
        orchestrator.StartBusinessServices(stop.OriginallyRunning, (name, _) =>
        {
            readiness.Add(name);
            return Task.CompletedTask;
        });
        AssertEqual(string.Join(",", ServiceNames.BusinessStartOrder), string.Join(",", readiness));
        Assert(ServiceNames.BusinessStartOrder.All(n => controller.States[n] == LishoufuServiceState.Running),
            "services not started");
    }

    private static void TestServiceReadinessFailure()
    {
        var controller = new FakeServiceController();
        var names = ServiceNames.BusinessStartOrder;
        foreach (var name in names)
        {
            controller.States[name] = LishoufuServiceState.Stopped;
        }

        var orchestrator = new ServiceOrchestrator(controller, TimeSpan.FromMilliseconds(1), TimeSpan.FromSeconds(2));
        AssertThrows<ServiceStartException>(() => orchestrator.StartBusinessServices(
            names,
            (name, _) =>
            {
                if (name == ServiceNames.Web)
                {
                    throw new InvalidOperationException("not ready");
                }

                return Task.CompletedTask;
            }));
        Assert(controller.States[ServiceNames.Php] == LishoufuServiceState.Stopped, "started PHP was not stopped");
        Assert(controller.States[ServiceNames.Web] == LishoufuServiceState.Stopped, "started Web was not stopped");
    }

    private static void TestRecoveryGateNoJournal()
    {
        WithTempTree(root =>
        {
            var controller = new FakeServiceController();
            var gate = new RecoveryGate(
                Path.Combine(root, "install"),
                Path.Combine(root, "data"),
                controller,
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1));
            var result = gate.RunAsync().GetAwaiter().GetResult();
            Assert(!result.Recovered, "gate recovered without journal");
            AssertEqual("no journal", result.Message);
        });
    }

    private static void TestRecoveryGateRecovery()
    {
        WithTempTree(root =>
        {
            var installRoot = Path.Combine(root, "install");
            var dataRoot = Path.Combine(root, "data");
            var target = Path.Combine(installRoot, "server", "backend", "app.php");
            Write(installRoot, "server/backend/app.php", "new");
            var oldBytes = Encoding.UTF8.GetBytes("old");
            var newBytes = Encoding.UTF8.GetBytes("new");
            var beforeSha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(oldBytes)).ToLowerInvariant();
            var afterSha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(newBytes)).ToLowerInvariant();
            var runId = "run-gate-recovery";
            var rollback = Path.Combine(dataRoot, "upgrade", "rollback", runId, "server", "backend", "app.php");
            Directory.CreateDirectory(Path.GetDirectoryName(rollback)!);
            File.WriteAllBytes(rollback, oldBytes);
            var journals = new JournalStore(dataRoot);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 2,
                Phase = "files",
                PendingAction = "files",
                ServicesBefore = new List<string> { ServiceNames.Php },
            };
            var files = new FileJournal
            {
                RunId = runId,
                PhaseSeq = 2,
                Entries = new List<FileJournalEntry>
                {
                    new()
                    {
                        Seq = 1,
                        Op = "replace",
                        Path = "server/backend/app.php",
                        Target = target,
                        RollbackPath = rollback,
                        BeforeExists = true,
                        BeforeSize = oldBytes.Length,
                        BeforeSha256 = beforeSha,
                        AfterSize = newBytes.Length,
                        AfterSha256 = afterSha,
                        State = "pending",
                    },
                },
            };
            journals.WriteInitial(top, files, new MigrationJournal { RunId = runId, PhaseSeq = 2 });

            var controller = new FakeServiceController();
            controller.States[ServiceNames.Php] = LishoufuServiceState.Stopped;
            var ready = new List<string>();
            var gate = new RecoveryGate(
                installRoot,
                dataRoot,
                controller,
                (name, _) =>
                {
                    ready.Add(name);
                    return Task.CompletedTask;
                },
                lockTimeout: TimeSpan.FromSeconds(1));
            var result = gate.RunAsync().GetAwaiter().GetResult();
            Assert(result.Recovered, "gate did not recover");
            AssertEqual("old", File.ReadAllText(target));
            AssertEqual("rolled-back", journals.ReadTop().Phase);
            Assert(controller.States[ServiceNames.Php] == LishoufuServiceState.Running, "PHP not started");
            AssertEqual(ServiceNames.Php, string.Join(",", ready));
        });
    }

    private sealed class FakeServiceController : IServiceController
    {
        public Dictionary<string, LishoufuServiceState> States { get; } = new(StringComparer.Ordinal);

        public LishoufuServiceState GetState(string serviceName)
            => States.TryGetValue(serviceName, out var state) ? state : LishoufuServiceState.Missing;

        public void Start(string serviceName) => States[serviceName] = LishoufuServiceState.Running;

        public void Stop(string serviceName) => States[serviceName] = LishoufuServiceState.Stopped;
    }

    private static void ReplaceZipEntry(string zipPath, string name, byte[] bytes)
    {
        using var stream = File.Open(zipPath, FileMode.Open, FileAccess.ReadWrite, FileShare.None);
        using var archive = new ZipArchive(stream, ZipArchiveMode.Update);
        var entry = archive.GetEntry(name) ?? throw new InvalidOperationException($"missing zip entry {name}");
        entry.Delete();
        var replacement = archive.CreateEntry(name, CompressionLevel.Optimal);
        using var output = replacement.Open();
        output.Write(bytes);
    }

    private static void Write(string root, string relativePath, string content)
    {
        var path = Path.Combine(root, relativePath.Replace('/', Path.DirectorySeparatorChar));
        Directory.CreateDirectory(Path.GetDirectoryName(path) ?? root);
        File.WriteAllText(path, content, new UTF8Encoding(false));
    }

    private static void WithTempTree(Action<string> action)
    {
        var root = Path.Combine(Path.GetTempPath(), "lishoufu-off07-tests-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        try
        {
            action(root);
        }
        finally
        {
            try
            {
                Directory.Delete(root, recursive: true);
            }
            catch
            {
                // Test cleanup is best effort.
            }
        }
    }

    private static void Assert(bool condition, string message)
    {
        if (!condition)
        {
            throw new InvalidOperationException(message);
        }
    }

    private static void AssertEqual<T>(T expected, T actual)
    {
        if (!EqualityComparer<T>.Default.Equals(expected, actual))
        {
            throw new InvalidOperationException($"expected {expected}, actual {actual}");
        }
    }

    private static void AssertThrows<T>(Action action)
        where T : Exception
    {
        try
        {
            action();
        }
        catch (T)
        {
            return;
        }

        throw new InvalidOperationException($"expected {typeof(T).Name}");
    }
}
