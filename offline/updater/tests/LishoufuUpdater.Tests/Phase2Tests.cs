using System.Buffers.Binary;
using System.Diagnostics;
using System.Security.Cryptography;
using System.Text.RegularExpressions;
using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Backup;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Database;
using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Health;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Locks;
using Lishoufu.Updater.Core.Model;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Platform;
using Lishoufu.Updater.Core.Recovery;
using Lishoufu.Updater.Core.Services;
using Lishoufu.Updater.Core.State;
using Lishoufu.Updater.Core.Upgrade;
using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class Phase2Tests
{
    [Fact]
    public async Task MigrationRunnerAppliesOrderedMigrationsAndRecordsChecksums()
    {
        var root = NewTempDirectory();
        try
        {
            var package = BuildPackage(root, includeMigrations: true);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            var journals = new JournalStore(Path.Combine(root, "data"));
            var top = new UpgradeJournal { RunId = "run-migration", PhaseSeq = 1, Phase = "database-dumped" };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = top.RunId, PhaseSeq = 1 },
                new MigrationJournal { RunId = top.RunId, PhaseSeq = 1 });
            var install = CreateInstalledCatalog(root);
            var executor = new FakeMigrationExecutor { Catalog = InstalledCatalogMap() };
            var runner = new MigrationRunner(executor, install);

            var result = await runner.ApplyAsync(
                verified,
                Database(),
                journals,
                top,
                TimeSpan.FromSeconds(3));

            Assert.Equal(1, result.Applied);
            Assert.Equal(0, result.Skipped);
            Assert.Equal("server/migrations/20261101_01_test.sql", executor.Applied.Single());
            Assert.Equal("migrations-done", journals.ReadTop().Phase);
            Assert.Equal("applied", journals.ReadMigrations().New.Single().State);
            Assert.Equal("applied", journals.ReadMigrations().State);
            Assert.Equal(
                Sha256(Path.Combine(install, "server", "migrations", "migrations.json")),
                journals.ReadMigrations().CurrentCatalogSha256);
            Assert.Equal(
                Sha256(Path.Combine(verified.ExtractedDirectory, "payload", "server", "migrations", "migrations.json")),
                journals.ReadMigrations().NewCatalogSha256);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task MigrationRunnerRejectsUpgradeWhenRequiredColumnIsMissing()
    {
        var root = NewTempDirectory();
        try
        {
            var package = BuildPackage(root, includeMigrations: true);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            var journals = new JournalStore(Path.Combine(root, "data"));
            var top = new UpgradeJournal { RunId = "run-migration-schema", PhaseSeq = 1, Phase = "database-dumped" };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = top.RunId, PhaseSeq = 1 },
                new MigrationJournal { RunId = top.RunId, PhaseSeq = 1 });
            var install = CreateInstalledCatalog(root);
            var executor = new FakeMigrationExecutor
            {
                Catalog = InstalledCatalogMap(),
                HasRequiredColumn = false,
            };
            var runner = new MigrationRunner(executor, install);

            var ex = await Assert.ThrowsAsync<MigrationException>(() => runner.ApplyAsync(
                verified,
                Database(),
                journals,
                top,
                TimeSpan.FromSeconds(3)));

            Assert.Contains("tbl_cashiers.must_change_password", ex.Message);
            Assert.NotEqual("applied", journals.ReadMigrations().State);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task MigrationRunnerRejectsDatabaseCatalogExtraEntry()
    {
        var root = NewTempDirectory();
        try
        {
            var package = BuildPackage(root, includeMigrations: true);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            var journals = new JournalStore(Path.Combine(root, "data"));
            var top = new UpgradeJournal { RunId = "run-checksum", PhaseSeq = 1, Phase = "database-dumped" };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = top.RunId, PhaseSeq = 1 },
                new MigrationJournal { RunId = top.RunId, PhaseSeq = 1 });
            var install = CreateInstalledCatalog(root);
            var executor = new FakeMigrationExecutor
            {
                Catalog = new Dictionary<string, DatabaseMigrationCatalogEntry>
                {
                    ["schema.sql"] = new DatabaseMigrationCatalogEntry(TestSchema.Sha256, TestSchema.Size, "schema"),
                    ["20261101_01_test.sql"] = new DatabaseMigrationCatalogEntry(new string('a', 64), 1, "migration"),
                },
            };
            var runner = new MigrationRunner(executor, install);

            await Assert.ThrowsAsync<MigrationException>(() => runner.ApplyAsync(
                verified,
                Database(),
                journals,
                top,
                TimeSpan.FromSeconds(3)));
            Assert.Empty(executor.Applied);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task OrchestratorRunsBackupDumpMigrationsFilesStateAndServices()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "server/backend/app.php", "old");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker();
            var database = new FakeDatabaseSnapshot();
            var migrations = new FakeMigrationRunner();
            var controller = AllRunningController();
            var readiness = new List<string>();
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                migrations,
                controller,
                (name, _) =>
                {
                    readiness.Add(name);
                    return Task.CompletedTask;
                });

            var result = await orchestrator.ApplyAsync(verified, current, "run-phase2-ok");

            Assert.True(File.Exists(backup.ContainerPath));
            Assert.Equal(1, backup.VerifyCalls);
            Assert.True(database.DumpCalled);
            Assert.Equal(1, migrations.Calls);
            Assert.Equal("new", File.ReadAllText(Path.Combine(install, "server", "backend", "app.php")));
            Assert.Equal("2026.11.01.1", stateStore.Load(install).ProductVersion);
            var installedJson = File.ReadAllText(Path.Combine(data, "upgrade", "installed.json"));
            Assert.Contains("\"sha256SumsKeyId\": \"phase2-sums\"", installedJson, StringComparison.Ordinal);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            var completedTop = new JournalStore(data).ReadTop();
            Assert.Equal("completed", completedTop.Phase);
            Assert.True(completedTop.BackupVerified);
            Assert.Equal(new string('b', 64), completedTop.BackupPayloadSha256);
            Assert.Equal(ServiceNames.BusinessStartOrder.Length, readiness.Count);
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
            Assert.Equal("run-phase2-ok", result.RunId);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task OrchestratorRestoresDatabaseAndFilesWhenMigrationFails()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "server/backend/app.php", "old");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker();
            var database = new FakeDatabaseSnapshot();
            var migrations = new FakeMigrationRunner { Fail = true };
            var controller = AllRunningController();
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                migrations,
                controller,
                (_, _) => Task.CompletedTask);

            await Assert.ThrowsAsync<UpgradeException>(() =>
                orchestrator.ApplyAsync(verified, current, "run-phase2-fail"));

            Assert.True(database.RestoreCalled);
            Assert.Equal("old", File.ReadAllText(Path.Combine(install, "server", "backend", "app.php")));
            Assert.Equal("2026.10.31.1", stateStore.Load(install).ProductVersion);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.Equal("rolled-back", new JournalStore(data).ReadTop().Phase);
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void MigrationCatalogRejectsMissingDatabaseEntry()
    {
        var installed = Catalog(Entry("old1.sql", 'a'));
        var databaseCatalog = new Dictionary<string, DatabaseMigrationCatalogEntry>(StringComparer.Ordinal)
        {
            ["schema.sql"] = new DatabaseMigrationCatalogEntry(TestSchema.Sha256, TestSchema.Size, "schema"),
        };
        Assert.Throws<MigrationException>(() =>
            MigrationCatalogContract.ValidateDatabaseMatchesInstalled(installed, databaseCatalog));
    }

    [Fact]
    public void MigrationCatalogRejectsExtraDatabaseEntry()
    {
        var installed = Catalog();
        var databaseCatalog = new Dictionary<string, DatabaseMigrationCatalogEntry>(StringComparer.Ordinal)
        {
            ["schema.sql"] = new DatabaseMigrationCatalogEntry(TestSchema.Sha256, TestSchema.Size, "schema"),
            ["extra.sql"] = new DatabaseMigrationCatalogEntry(new string('a', 64), 1, "migration"),
        };
        Assert.Throws<MigrationException>(() =>
            MigrationCatalogContract.ValidateDatabaseMatchesInstalled(installed, databaseCatalog));
    }

    [Fact]
    public void MigrationCatalogRejectsReorderedOldMigrations()
    {
        var installed = Catalog(Entry("old1.sql", 'a'), Entry("old2.sql", 'b'));
        var update = Catalog(Entry("old2.sql", 'b'), Entry("old1.sql", 'a'), Entry("new.sql", 'd'));
        Assert.Throws<MigrationException>(() =>
            MigrationCatalogContract.ValidateAppendOnly(
                installed,
                update,
                new[] { Manifest("new.sql", 'd') }));
    }

    [Fact]
    public void MigrationCatalogRejectsDeletedOldMigration()
    {
        var installed = Catalog(Entry("old1.sql", 'a'), Entry("old2.sql", 'b'));
        var update = Catalog(Entry("old1.sql", 'a'), Entry("new.sql", 'd'));
        Assert.Throws<MigrationException>(() =>
            MigrationCatalogContract.ValidateAppendOnly(
                installed,
                update,
                new[] { Manifest("new.sql", 'd') }));
    }

    [Fact]
    public void MigrationCatalogRejectsNewSqlNotInManifest()
    {
        var installed = Catalog(Entry("old1.sql", 'a'));
        var update = Catalog(Entry("old1.sql", 'a'), Entry("new.sql", 'd'));
        Assert.Throws<MigrationException>(() =>
            MigrationCatalogContract.ValidateAppendOnly(installed, update, Array.Empty<ManifestMigration>()));
    }

    private static MigrationCatalogDocument Catalog(params MigrationCatalogEntry[] migrations)
        => new()
        {
            SchemaVersion = 1,
            Schema = TestSchema,
            Migrations = migrations.ToList(),
        };

    private static MigrationCatalogEntry Entry(string path, char sha)
        => new() { Path = path, Size = 1, Sha256 = new string(sha, 64) };

    private static ManifestMigration Manifest(string path, char sha)
        => new() { Path = "server/migrations/" + path, Size = 1, Sha256 = new string(sha, 64) };

    [Fact]
    public async Task OrchestratorRechecksCashierBeforeFileTransaction()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false, includeCashier: true);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "cashier/CashRegister.exe", "old-cashier");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker();
            var database = new FakeDatabaseSnapshot();
            var migrations = new FakeMigrationRunner();
            var controller = AllRunningController();
            var probe = new SequenceCashierProcessProbe(
                Array.Empty<string>(),
                new[] { "CashRegister" });
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                migrations,
                controller,
                (_, _) => Task.CompletedTask,
                cashierProcessProbe: probe);

            await Assert.ThrowsAsync<UpgradeException>(() =>
                orchestrator.ApplyAsync(verified, current, "run-cashier-toctou"));

            Assert.True(database.RestoreCalled);
            Assert.Equal("old-cashier", File.ReadAllText(Path.Combine(install, "cashier", "CashRegister.exe")));
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.Equal("rolled-back", new JournalStore(data).ReadTop().Phase);
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task OrchestratorPreflightFailsBeforeSideEffectsWhenCatalogMissing()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "server/backend/app.php", "old");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker();
            var database = new FakeDatabaseSnapshot();
            var controller = AllRunningController();
            var realRunner = new MigrationRunner(new FakeMigrationExecutor(), install);
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                new FakeMigrationRunner(),
                controller,
                (_, _) => Task.CompletedTask,
                migrationRunnerOverride: realRunner);

            await Assert.ThrowsAsync<MigrationException>(() =>
                orchestrator.ApplyAsync(verified, current, "run-preflight-missing"));

            Assert.Empty(backup.ContainerPath);
            Assert.Equal(0, backup.VerifyCalls);
            Assert.False(database.DumpCalled);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.False(new JournalStore(data).Exists);
            Assert.Equal("old", File.ReadAllText(Path.Combine(install, "server", "backend", "app.php")));
            Assert.Equal("2026.10.31.1", stateStore.Load(install).ProductVersion);
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task OrchestratorRefusesCashierPayloadWhenCashRegisterIsRunning()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false, includeCashier: true);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "cashier/CashRegister.exe", "old-cashier");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker();
            var database = new FakeDatabaseSnapshot();
            var migrations = new FakeMigrationRunner();
            var controller = AllRunningController();
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                migrations,
                controller,
                (_, _) => Task.CompletedTask,
                cashierProcessProbe: new FakeCashierProcessProbe(new[] { "CashRegister" }));

            await Assert.ThrowsAsync<UpgradeException>(() =>
                orchestrator.ApplyAsync(verified, current, "run-cashier-running"));

            Assert.Equal("old-cashier", File.ReadAllText(Path.Combine(install, "cashier", "CashRegister.exe")));
            Assert.False(database.DumpCalled);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task RecoveryGateHandlesJournalTokenBeforeFlagCreate()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            const string runId = "run-flag-before-create";
            const string token = "token-before-create";
            var journals = new JournalStore(data);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 4,
                Phase = "flag-pending",
                PendingAction = "maintenance-flag",
                MaintenanceToken = token,
                ServicesBefore = new List<string> { ServiceNames.Php },
            };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 4 },
                new MigrationJournal { RunId = runId, PhaseSeq = 4 });
            var controller = new FakeServiceController();
            controller.States[ServiceNames.Php] = LishoufuServiceState.Stopped;
            var gate = new RecoveryGate(
                install,
                data,
                controller,
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1));

            var result = await gate.RunAsync();

            Assert.True(result.Recovered);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.Equal(LishoufuServiceState.Running, controller.GetState(ServiceNames.Php));
            Assert.Equal("recovered", journals.ReadTop().Phase);
            Assert.Null(journals.ReadTop().MaintenanceToken);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task RecoveryGateHandlesFlagCreateBeforeJournalUpdate()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            const string runId = "run-flag-before-update";
            const string token = "token-before-update";
            var journals = new JournalStore(data);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 5,
                Phase = "flag-pending",
                PendingAction = "maintenance-flag",
                MaintenanceToken = token,
                ServicesBefore = new List<string> { ServiceNames.Php },
            };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 5 },
                new MigrationJournal { RunId = runId, PhaseSeq = 5 });
            var flagPath = Path.Combine(data, "backups", "maintenance.flag");
            MaintenanceFlag.Create(flagPath, runId, token);
            var controller = new FakeServiceController();
            controller.States[ServiceNames.Php] = LishoufuServiceState.Stopped;
            var gate = new RecoveryGate(
                install,
                data,
                controller,
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1));

            var result = await gate.RunAsync();

            Assert.True(result.Recovered);
            Assert.False(File.Exists(flagPath));
            Assert.Equal(LishoufuServiceState.Running, controller.GetState(ServiceNames.Php));
            Assert.Equal("recovered", journals.ReadTop().Phase);
            Assert.Null(journals.ReadTop().MaintenanceToken);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void BackupContainerInspectorReadsActualVendorRecipient()
    {
        var path = Path.Combine(Path.GetTempPath(), "lishoufu-off07-container-" + Guid.NewGuid().ToString("N") + ".lsfbak");
        try
        {
            var header = Encoding.UTF8.GetBytes(
                "{\"format\":\"lsf-offline-backup\",\"version\":1," +
                "\"recipients\":[{\"type\":\"local-dpapi\"},{\"type\":\"vendor-x25519\"}]}");
            using (var stream = File.Create(path))
            {
                stream.Write(Encoding.ASCII.GetBytes("LSFBAK1" + (char)10));
                Span<byte> length = stackalloc byte[4];
                BinaryPrimitives.WriteInt32BigEndian(length, header.Length);
                stream.Write(length);
                stream.Write(header);
            }

            var types = BackupContainerInspector.ReadRecipientTypes(path);
            Assert.Contains("vendor-x25519", types);
            Assert.Contains("local-dpapi", types);
        }
        finally
        {
            File.Delete(path);
        }
    }

    [Fact]
    public void RestoreControlLockIsUnderBackupsDirectory()
    {
        var root = NewTempDirectory();
        try
        {
            var upgrade = Path.Combine(root, "upgrade");
            var backups = Path.Combine(root, "backups");
            using var locks = UpgradeControlLocks.Acquire(
                upgrade,
                backups,
                TimeSpan.FromSeconds(1));
            Assert.True(File.Exists(Path.Combine(backups, "restore-control.lock")));
            Assert.False(File.Exists(Path.Combine(upgrade, "restore-control.lock")));
            Assert.True(File.Exists(Path.Combine(upgrade, "upgrade-control.lock")));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void PortableVendorBackupRequiresVendorFiles()
    {
        var root = NewTempDirectory();
        try
        {
            var script = Path.Combine(root, "backup-instance.ps1");
            File.WriteAllText(script, "param()", new UTF8Encoding(false));
            Assert.Throws<BackupInvocationException>(() => new PowerShellBackupInvoker(
                script,
                root,
                new[] { "backup-instance.ps1" },
                requirePortableVendor: true));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task OrchestratorStopsBeforeDumpWhenBackupVerifyFails()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "server/backend/app.php", "old");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker { VerifyFail = true };
            var database = new FakeDatabaseSnapshot();
            var migrations = new FakeMigrationRunner();
            var controller = AllRunningController();
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                migrations,
                controller,
                (_, _) => Task.CompletedTask);

            await Assert.ThrowsAsync<UpgradeException>(() =>
                orchestrator.ApplyAsync(verified, current, "run-phase2-verify-fail"));

            Assert.Equal(1, backup.VerifyCalls);
            Assert.False(database.DumpCalled);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.Equal("old", File.ReadAllText(Path.Combine(install, "server", "backend", "app.php")));
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task OrchestratorRestartsServicesWhenBackupFails()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            var package = BuildPackage(root, includeMigrations: false);
            using var verified = PackageVerifier.Verify(
                package.PackagePath,
                package.KeyRing,
                Path.Combine(root, "extract"),
                "1.0.0");
            Write(install, "server/backend/app.php", "old");
            var stateStore = CreateBaseline(data, install);
            var current = stateStore.Load(install);
            var backup = new FakeBackupInvoker { Fail = true };
            var database = new FakeDatabaseSnapshot();
            var migrations = new FakeMigrationRunner();
            var controller = AllRunningController();
            var orchestrator = CreateOrchestrator(
                install,
                data,
                backup,
                database,
                migrations,
                controller,
                (_, _) => Task.CompletedTask);

            await Assert.ThrowsAsync<UpgradeException>(() =>
                orchestrator.ApplyAsync(verified, current, "run-phase2-backup-fail"));

            Assert.False(database.DumpCalled);
            Assert.Equal(0, migrations.Calls);
            Assert.Equal("old", File.ReadAllText(Path.Combine(install, "server", "backend", "app.php")));
            Assert.Equal("2026.10.31.1", stateStore.Load(install).ProductVersion);
            Assert.False(File.Exists(Path.Combine(data, "backups", "maintenance.flag")));
            Assert.Equal("rolled-back", new JournalStore(data).ReadTop().Phase);
            Assert.All(ServiceNames.BusinessStartOrder, name => Assert.Equal(LishoufuServiceState.Running, controller.GetState(name)));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Theory]
    [InlineData("")]
    [InlineData("bad-name")]
    [InlineData("../escape")]
    [InlineData("name;drop")]
    public void UnsafeDatabaseNamesAreRejected(string name)
    {
        Assert.Throws<DatabaseOperationException>(() => MySqlDatabaseSnapshotService.ValidateDatabaseName(name));
    }

    [Fact]
    public async Task MySqlDefaultsFileIsAclRestrictedAndDeleted()
    {
        var root = NewTempDirectory();
        try
        {
            string path;
            using (var file = MySqlDefaultsFile.Create(Database(), root))
            {
                path = file.Path;
                Assert.True(File.Exists(path));
                var psi = new ProcessStartInfo(SystemToolPaths.Icacls)
                {
                    UseShellExecute = false,
                    RedirectStandardOutput = true,
                    RedirectStandardError = true,
                    CreateNoWindow = true,
                };
                psi.ArgumentList.Add(path);
                using var process = Process.Start(psi)!;
                var stdout = process.StandardOutput.ReadToEndAsync();
                _ = process.StandardError.ReadToEndAsync();
                await process.WaitForExitAsync();
                Assert.Equal(0, process.ExitCode);
                var output = await stdout;
                Assert.Equal(2, Regex.Matches(output, @"\(F\)").Count);
            }

            Assert.False(File.Exists(path));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void DatabaseObjectRollbackDropsOnlyObjectsMissingFromSnapshot()
    {
        var before = new DatabaseObjectInventory
        {
            Database = "Shop",
            Objects = new List<DatabaseObject>
            {
                new(DatabaseObjectKind.Table, "keep"),
            },
        };
        var current = new DatabaseObjectInventory
        {
            Database = "Shop",
            Objects = new List<DatabaseObject>
            {
                new(DatabaseObjectKind.Table, "keep"),
                new(DatabaseObjectKind.Table, "extra_table"),
                new(DatabaseObjectKind.View, "extra_view"),
                new(DatabaseObjectKind.Procedure, "extra_proc"),
            },
        };

        var extras = DatabaseObjectRollback.FindExtras(before, current);
        var script = DatabaseObjectRollback.BuildDropScript(extras, "Shop");

        Assert.Contains("DROP TABLE IF EXISTS `Shop`.`extra_table`;", script, StringComparison.Ordinal);
        Assert.Contains("DROP VIEW IF EXISTS `Shop`.`extra_view`;", script, StringComparison.Ordinal);
        Assert.Contains("DROP PROCEDURE IF EXISTS `Shop`.`extra_proc`;", script, StringComparison.Ordinal);
        Assert.DoesNotContain("`keep`", script, StringComparison.Ordinal);
        Assert.Contains("SET FOREIGN_KEY_CHECKS=0;", script, StringComparison.Ordinal);
        Assert.True(
            script.IndexOf("extra_view", StringComparison.Ordinal)
            < script.IndexOf("extra_table", StringComparison.Ordinal));
    }

    [Fact]
    public void SchemaMigrationFilenameUsesInstallerBasename()
    {
        Assert.Equal(
            "20261101_01_test.sql",
            MySqlMigrationExecutor.DatabaseFilename("server/migrations/20261101_01_test.sql"));
    }

    [Fact]
    public async Task RecoveryGateRestoresStateBackup()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            var runId = "run-recover-state";
            var stateBackup = Path.Combine(data, "upgrade", "state", runId);
            Directory.CreateDirectory(stateBackup);
            var oldInstalled = "{\"productVersion\":\"2026.10.31.1\",\"releaseSequence\":1}";
            var oldMirror = "{\"productVersion\":\"2026.10.31.1\"}";
            File.WriteAllText(Path.Combine(stateBackup, "installed.json"), oldInstalled, new UTF8Encoding(false));
            File.WriteAllText(Path.Combine(stateBackup, "installation.json"), oldMirror, new UTF8Encoding(false));
            Directory.CreateDirectory(Path.Combine(data, "config"));
            File.WriteAllText(
                Path.Combine(data, "config", "installation.json"),
                "{\"productVersion\":\"2026.11.01.1\"}",
                new UTF8Encoding(false));
            Directory.CreateDirectory(Path.Combine(data, "upgrade"));
            File.WriteAllText(
                Path.Combine(data, "upgrade", "installed.json"),
                "{\"productVersion\":\"2026.11.01.1\",\"releaseSequence\":2}",
                new UTF8Encoding(false));
            var journals = new JournalStore(data);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 8,
                Phase = "state-saved",
                PendingAction = "none",
            };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 8 },
                new MigrationJournal { RunId = runId, PhaseSeq = 8 });
            var gate = new RecoveryGate(
                install,
                data,
                new FakeServiceController(),
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1));

            await gate.RunAsync();

            Assert.Contains("2026.10.31.1", File.ReadAllText(Path.Combine(data, "upgrade", "installed.json")));
            Assert.Contains("2026.10.31.1", File.ReadAllText(Path.Combine(data, "config", "installation.json")));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task RecoveryGateStartsServicesWithoutJournal()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            var controller = new FakeServiceController();
            controller.States[ServiceNames.Php] = LishoufuServiceState.Stopped;
            var ready = new List<string>();
            var gate = new RecoveryGate(
                install,
                data,
                controller,
                (name, _) =>
                {
                    ready.Add(name);
                    return Task.CompletedTask;
                },
                lockTimeout: TimeSpan.FromSeconds(1));

            var result = await gate.RunAsync();

            Assert.False(result.Recovered);
            Assert.Equal("no journal; started services", result.Message);
            Assert.Equal(LishoufuServiceState.Running, controller.GetState(ServiceNames.Php));
            Assert.Contains(ServiceNames.Php, ready);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task RecoveryGateCommittedDoesNotRollbackOrRestoreDump()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            const string runId = "run-committed";
            const string token = "token-committed";
            var dumpPath = Path.Combine(data, "upgrade", "database", runId + ".sql");
            Directory.CreateDirectory(Path.GetDirectoryName(dumpPath)!);
            File.WriteAllText(dumpPath, "dump", new UTF8Encoding(false));
            var journals = new JournalStore(data);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 8,
                Phase = "committed",
                PendingAction = "none",
                ServicesBefore = new List<string> { ServiceNames.Php },
                DatabaseDumpPath = dumpPath,
                DatabaseDumpSha256 = new string('a', 64),
                DatabaseDumpSize = 4,
                MaintenanceToken = token,
            };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 8 },
                new MigrationJournal { RunId = runId, PhaseSeq = 8 });
            var flagPath = Path.Combine(data, "backups", "maintenance.flag");
            MaintenanceFlag.Create(flagPath, runId, token);
            var controller = new FakeServiceController();
            controller.States[ServiceNames.Php] = LishoufuServiceState.Stopped;
            var restored = false;
            var gate = new RecoveryGate(
                install,
                data,
                controller,
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1),
                databaseRecovery: (_, _) =>
                {
                    restored = true;
                    return Task.CompletedTask;
                });

            var result = await gate.RunAsync();

            Assert.False(restored);
            Assert.False(File.Exists(flagPath));
            Assert.Equal(LishoufuServiceState.Running, controller.GetState(ServiceNames.Php));
            Assert.Equal("completed", journals.ReadTop().Phase);
            Assert.Equal("completed", result.Message);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void EmbeddedApplyKeyRingMatchesD01PublicKeys()
    {
        var ring = EmbeddedUpdateKeyRing.Load();
        var manifest = ring.GetKey(EmbeddedUpdateKeyRing.ManifestKeyId, "manifest");
        var sums = ring.GetKey(EmbeddedUpdateKeyRing.SumsKeyId, "sums");
        Assert.Equal("28a831750b447489424646201a9da0af7aeeb5d861cb935ba9058ac30c68b337", manifest.PublicKeySha256);
        Assert.Equal("062d44c8a2fc916abca122767087aea3b6f63b4495830b50f9abb04656f1e181", sums.PublicKeySha256);
    }

    [Fact]
    public async Task RecoveryGateClearsStaleFlagAfterCompletedCommit()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            const string runId = "run-completed";
            const string token = "token-completed";
            var journals = new JournalStore(data);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 9,
                Phase = "completed",
                PendingAction = "none",
                MaintenanceToken = token,
            };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 9 },
                new MigrationJournal { RunId = runId, PhaseSeq = 9 });
            var flagPath = Path.Combine(data, "backups", "maintenance.flag");
            MaintenanceFlag.Create(flagPath, runId, token);
            var gate = new RecoveryGate(
                install,
                data,
                new FakeServiceController(),
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1));

            var result = await gate.RunAsync();

            Assert.False(result.Recovered);
            Assert.Equal("completed", result.Message);
            Assert.False(File.Exists(flagPath));
            Assert.Null(journals.ReadTop().MaintenanceToken);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public async Task RecoveryGateRestoresDatabaseAndClearsMaintenanceFlag()
    {
        var root = NewTempDirectory();
        try
        {
            var install = Path.Combine(root, "install");
            var data = Path.Combine(root, "data");
            Directory.CreateDirectory(install);
            var runId = "run-recover-db";
            var token = "token-recover-db";
            var dumpPath = Path.Combine(data, "upgrade", "database", runId + ".sql");
            Directory.CreateDirectory(Path.GetDirectoryName(dumpPath)!);
            File.WriteAllText(dumpPath, "dump");
            var journals = new JournalStore(data);
            var top = new UpgradeJournal
            {
                RunId = runId,
                PhaseSeq = 4,
                Phase = "migrations",
                PendingAction = "migration:1",
                ServicesBefore = new List<string> { ServiceNames.Php },
                DatabaseDumpPath = dumpPath,
                DatabaseDumpSha256 = new string('a', 64),
                DatabaseDumpSize = 4,
                MaintenanceToken = token,
            };
            journals.WriteInitial(
                top,
                new FileJournal { RunId = runId, PhaseSeq = 4 },
                new MigrationJournal { RunId = runId, PhaseSeq = 4 });
            var flagPath = Path.Combine(data, "backups", "maintenance.flag");
            MaintenanceFlag.Create(flagPath, runId, token);
            var controller = new FakeServiceController();
            controller.States[ServiceNames.Php] = LishoufuServiceState.Stopped;
            var restored = false;
            var gate = new RecoveryGate(
                install,
                data,
                controller,
                (_, _) => Task.CompletedTask,
                lockTimeout: TimeSpan.FromSeconds(1),
                databaseRecovery: (journal, _) =>
                {
                    restored = true;
                    Assert.Equal(dumpPath, journal.DatabaseDumpPath);
                    return Task.CompletedTask;
                });

            var result = await gate.RunAsync();

            Assert.True(result.Recovered);
            Assert.True(restored);
            Assert.False(File.Exists(flagPath));
            Assert.Equal(LishoufuServiceState.Running, controller.GetState(ServiceNames.Php));
            Assert.Equal("recovered", journals.ReadTop().Phase);
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    private static UpgradeOrchestrator CreateOrchestrator(
        string install,
        string data,
        IBackupInvoker backup,
        IDatabaseSnapshotService database,
        IMigrationRunner migrations,
        IServiceController services,
        Func<string, CancellationToken, Task> readiness,
        ICashierProcessProbe? cashierProcessProbe = null,
        IMigrationRunner? migrationRunnerOverride = null)
        => new(
            install,
            data,
            backup,
            database,
            migrationRunnerOverride ?? migrations,
            services,
            readiness,
            Database(),
            lockTimeout: TimeSpan.FromSeconds(2),
            backupTimeout: TimeSpan.FromSeconds(3),
            databaseTimeout: TimeSpan.FromSeconds(3),
            migrationTimeout: TimeSpan.FromSeconds(3),
            serviceInterval: TimeSpan.FromMilliseconds(1),
            serviceTimeout: TimeSpan.FromSeconds(2),
            cashierProcessProbe: cashierProcessProbe);

    private static InstallationStateStore CreateBaseline(string data, string install)
    {
        Directory.CreateDirectory(Path.Combine(data, "config"));
        File.WriteAllText(
            Path.Combine(data, "config", "installation.json"),
            "{\"productVersion\":\"2026.10.31.1\"}",
            new UTF8Encoding(false));
        var store = new InstallationStateStore(data);
        store.CreateBaseline("2026.10.31.1", 1, install);
        return store;
    }

    private static readonly MigrationCatalogEntry TestSchema = new()
    {
        Path = "schema.sql",
        Size = 1,
        Sha256 = new string('c', 64),
    };

    private static Dictionary<string, DatabaseMigrationCatalogEntry> InstalledCatalogMap()
        => new(StringComparer.Ordinal)
        {
            ["schema.sql"] = new DatabaseMigrationCatalogEntry(TestSchema.Sha256, TestSchema.Size, "schema"),
        };

    private static string CreateInstalledCatalog(string root)
    {
        var install = Path.Combine(root, "install");
        var catalog = new MigrationCatalogDocument
        {
            SchemaVersion = 1,
            Schema = TestSchema,
            Migrations = new List<MigrationCatalogEntry>(),
        };
        Write(
            install,
            "server/migrations/migrations.json",
            JsonSerializer.Serialize(catalog, new JsonSerializerOptions { WriteIndented = true }));
        return install;
    }

    private static PackageBuildResult BuildPackage(
        string root,
        bool includeMigrations,
        bool includeCashier = false)
    {
        var source = Path.Combine(root, "source");
        Write(source, "server/backend/app.php", "new");
        if (includeCashier)
        {
            Write(source, "cashier/CashRegister.exe", "fake-cashier");
        }
        var migrations = new List<string>();
        if (includeMigrations)
        {
            Write(source, "server/migrations/20261101_01_test.sql", "CREATE TABLE t (id INT);");
            migrations.Add("server/migrations/20261101_01_test.sql");
            var migrationPath = Path.Combine(source, "server", "migrations", "20261101_01_test.sql");
            var catalog = new MigrationCatalogDocument
            {
                SchemaVersion = 1,
                Schema = TestSchema,
                Migrations = new List<MigrationCatalogEntry>
                {
                    new()
                    {
                        Path = "20261101_01_test.sql",
                        Size = new FileInfo(migrationPath).Length,
                        Sha256 = Sha256(migrationPath),
                    },
                },
            };
            Write(
                source,
                "server/migrations/migrations.json",
                JsonSerializer.Serialize(catalog, new JsonSerializerOptions { WriteIndented = true }));
        }

        var (manifestKey, sumsKey) = Ed25519Crypto.GenerateKeyPair();
        return PackageBuilder.Build(new PackageBuildOptions(
            SourceRoot: source,
            OutputPackage: Path.Combine(root, "package.zip"),
            ManifestPrivateKey: manifestKey,
            ManifestKeyId: "phase2-manifest",
            Sha256SumsPrivateKey: sumsKey,
            Sha256SumsKeyId: "phase2-sums",
            BaseVersion: "2026.10.31.1",
            TargetVersion: "2026.11.01.1",
            ReleaseSequence: 2,
            MinUpdaterVersion: "1.0.0",
            WorkDirectory: Path.Combine(root, "build"),
            MigrationPaths: migrations));
    }

    private static DatabaseConnection Database()
        => new("127.0.0.1", 3306, "Shop", "app", "dummy");

    private static FakeServiceController AllRunningController()
    {
        var controller = new FakeServiceController();
        foreach (var name in ServiceNames.BusinessStartOrder)
        {
            controller.States[name] = LishoufuServiceState.Running;
        }

        return controller;
    }

    private static void Write(string root, string relativePath, string content)
    {
        var path = Path.Combine(root, relativePath.Replace('/', Path.DirectorySeparatorChar));
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        File.WriteAllText(path, content, new UTF8Encoding(false));
    }

    private static string NewTempDirectory()
    {
        var path = Path.Combine(Path.GetTempPath(), "lishoufu-off07-phase2-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(path);
        return path;
    }

    private sealed class FakeMigrationExecutor : IMySqlMigrationExecutor
    {
        public Dictionary<string, DatabaseMigrationCatalogEntry> Catalog { get; init; }
            = new(StringComparer.Ordinal);

        public List<string> Applied { get; } = new();

        /// <summary>Post-migration required-column probe result (default: present).</summary>
        public bool HasRequiredColumn { get; set; } = true;

        public Task<bool> HasColumnAsync(
            DatabaseConnection database,
            string table,
            string column,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
            => Task.FromResult(HasRequiredColumn);

        public Task<IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry>> GetCatalogAsync(
            DatabaseConnection database,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
            => Task.FromResult<IReadOnlyDictionary<string, DatabaseMigrationCatalogEntry>>(
                new Dictionary<string, DatabaseMigrationCatalogEntry>(Catalog, StringComparer.Ordinal));

        public Task<ExistingMigration?> GetExistingAsync(
            DatabaseConnection database,
            string filename,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
            => Task.FromResult<ExistingMigration?>(null);

        public Task ApplyAsync(
            DatabaseConnection database,
            string filePath,
            string filename,
            string sha256,
            long size,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
        {
            Assert.True(File.Exists(filePath));
            Assert.Equal(size, new FileInfo(filePath).Length);
            Assert.Equal(sha256, Sha256(filePath));
            Applied.Add(filename);
            Catalog[Path.GetFileName(filename)] = new DatabaseMigrationCatalogEntry(sha256, size, "migration");
            return Task.CompletedTask;
        }
    }

    private sealed class FakeBackupInvoker : IBackupInvoker
    {
        public bool Fail { get; init; }

        public bool VerifyFail { get; init; }

        public string ContainerPath { get; private set; } = string.Empty;

        public int VerifyCalls { get; private set; }

        public Task<BackupResult> RunAsync(
            string installRoot,
            string dataRoot,
            string outputContainer,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
        {
            if (Fail)
            {
                throw new BackupInvocationException("injected backup failure");
            }

            ContainerPath = Path.GetFullPath(outputContainer);
            Directory.CreateDirectory(Path.GetDirectoryName(ContainerPath)!);
            File.WriteAllText(ContainerPath, "backup", new UTF8Encoding(false));
            return Task.FromResult(new BackupResult(
                ContainerPath,
                Sha256(ContainerPath),
                "portable",
                1,
                new FileInfo(ContainerPath).Length,
                "{}",
                new[] { "local-dpapi", "vendor-x25519" }));
        }

        public Task<BackupVerifyResult> VerifyAsync(
            string installRoot,
            string dataRoot,
            string containerPath,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
        {
            VerifyCalls++;
            if (VerifyFail)
            {
                throw new BackupInvocationException("injected backup verify failure");
            }

            return Task.FromResult(new BackupVerifyResult(
                Path.GetFullPath(containerPath),
                true,
                "local-dpapi",
                new string('b', 64),
                new FileInfo(containerPath).Length,
                1,
                true,
                "{}",
                new[] { "local-dpapi", "vendor-x25519" }));
        }
    }

    private sealed class FakeDatabaseSnapshot : IDatabaseSnapshotService
    {
        public bool DumpCalled { get; private set; }

        public bool RestoreCalled { get; private set; }

        public Task<DatabaseDumpResult> DumpAsync(
            DatabaseConnection database,
            string outputPath,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
        {
            DumpCalled = true;
            Directory.CreateDirectory(Path.GetDirectoryName(outputPath)!);
            File.WriteAllText(outputPath, "dump", new UTF8Encoding(false));
            var inventoryPath = outputPath + ".objects.json";
            File.WriteAllText(
                inventoryPath,
                "{\"schemaVersion\":1,\"database\":\"Shop\",\"objects\":[]}",
                new UTF8Encoding(false));
            return Task.FromResult(new DatabaseDumpResult(
                Path.GetFullPath(outputPath),
                Sha256(outputPath),
                new FileInfo(outputPath).Length,
                Path.GetFullPath(inventoryPath),
                Sha256(inventoryPath),
                new FileInfo(inventoryPath).Length));
        }

        public Task RestoreAsync(
            DatabaseConnection database,
            DatabaseDumpResult dump,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
        {
            RestoreCalled = true;
            Assert.Equal(dump.Size, new FileInfo(dump.Path).Length);
            Assert.Equal(dump.Sha256, Sha256(dump.Path));
            Assert.Equal(dump.InventorySize, new FileInfo(dump.InventoryPath).Length);
            Assert.Equal(dump.InventorySha256, Sha256(dump.InventoryPath));
            return Task.CompletedTask;
        }
    }

    private sealed class FakeMigrationRunner : IMigrationRunner
    {
        public bool Fail { get; init; }

        public int Calls { get; private set; }

        public int PreflightCalls { get; private set; }

        public void Preflight(VerifiedPackage package) => PreflightCalls++;

        public Task<MigrationRunResult> ApplyAsync(
            VerifiedPackage package,
            DatabaseConnection database,
            JournalStore journals,
            UpgradeJournal top,
            TimeSpan timeout,
            CancellationToken cancellationToken = default)
        {
            Calls++;
            if (Fail)
            {
                throw new MigrationException("injected migration failure");
            }

            return Task.FromResult(new MigrationRunResult(0, 0));
        }
    }

    private sealed class FakeServiceController : IServiceController
    {
        public Dictionary<string, LishoufuServiceState> States { get; } = new(StringComparer.Ordinal);

        public LishoufuServiceState GetState(string serviceName)
            => States.TryGetValue(serviceName, out var state) ? state : LishoufuServiceState.Missing;

        public void Start(string serviceName) => States[serviceName] = LishoufuServiceState.Running;

        public void Stop(string serviceName) => States[serviceName] = LishoufuServiceState.Stopped;
    }

    private sealed class FakeCashierProcessProbe : ICashierProcessProbe
    {
        private readonly IReadOnlyList<string> _names;

        public FakeCashierProcessProbe(IReadOnlyList<string> names)
        {
            _names = names;
        }

        public IReadOnlyList<string> GetRunningCashRegisterProcesses() => _names;
    }

    private sealed class SequenceCashierProcessProbe : ICashierProcessProbe
    {
        private readonly Queue<IReadOnlyList<string>> _responses;

        public SequenceCashierProcessProbe(params IReadOnlyList<string>[] responses)
        {
            _responses = new Queue<IReadOnlyList<string>>(responses);
        }

        public IReadOnlyList<string> GetRunningCashRegisterProcesses()
            => _responses.Count > 0 ? _responses.Dequeue() : Array.Empty<string>();
    }

    private static string Sha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }
}
