using System.Text.Json.Serialization;

namespace Lishoufu.Updater.Core.Journal;

public sealed class UpgradeJournal
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; } = 1;

    [JsonPropertyName("runId")]
    public string RunId { get; init; } = string.Empty;

    [JsonPropertyName("phaseSeq")]
    public long PhaseSeq { get; set; }

    [JsonPropertyName("phase")]
    public string Phase { get; set; } = string.Empty;

    [JsonPropertyName("pendingAction")]
    public string PendingAction { get; set; } = "none";

    [JsonPropertyName("filesJournal")]
    public string FilesJournal { get; init; } = "upgrade.files.journal.json";

    [JsonPropertyName("migrationsJournal")]
    public string MigrationsJournal { get; init; } = "upgrade.migrations.journal.json";

    [JsonPropertyName("filesJournalSha256")]
    public string? FilesJournalSha256 { get; set; }

    [JsonPropertyName("migrationsJournalSha256")]
    public string? MigrationsJournalSha256 { get; set; }

    [JsonPropertyName("servicesBefore")]
    public List<string> ServicesBefore { get; set; } = new();

    [JsonPropertyName("servicesAfter")]
    public List<string> ServicesAfter { get; init; } = new();

    [JsonPropertyName("backupRunId")]
    public string? BackupRunId { get; set; }

    [JsonPropertyName("backupContainerSha256")]
    public string? BackupContainerSha256 { get; set; }

    [JsonPropertyName("backupContainerPath")]
    public string? BackupContainerPath { get; set; }

    [JsonPropertyName("backupVerified")]
    public bool BackupVerified { get; set; }

    [JsonPropertyName("backupPayloadSha256")]
    public string? BackupPayloadSha256 { get; set; }

    [JsonPropertyName("databaseDumpPath")]
    public string? DatabaseDumpPath { get; set; }

    [JsonPropertyName("databaseDumpSha256")]
    public string? DatabaseDumpSha256 { get; set; }

    [JsonPropertyName("databaseDumpSize")]
    public long? DatabaseDumpSize { get; set; }

    [JsonPropertyName("databaseObjectInventoryPath")]
    public string? DatabaseObjectInventoryPath { get; set; }

    [JsonPropertyName("databaseObjectInventorySha256")]
    public string? DatabaseObjectInventorySha256 { get; set; }

    [JsonPropertyName("databaseObjectInventorySize")]
    public long? DatabaseObjectInventorySize { get; set; }

    [JsonPropertyName("maintenanceToken")]
    public string? MaintenanceToken { get; set; }

    [JsonPropertyName("fromVersion")]
    public string? FromVersion { get; init; }

    [JsonPropertyName("fromReleaseSequence")]
    public long? FromReleaseSequence { get; init; }

    [JsonPropertyName("toVersion")]
    public string? ToVersion { get; init; }

    [JsonPropertyName("toReleaseSequence")]
    public long? ToReleaseSequence { get; init; }

    [JsonPropertyName("updatedAt")]
    public string UpdatedAt { get; set; } = DateTimeOffset.Now.ToString("O");
}

public sealed class FileJournal
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; } = 1;

    [JsonPropertyName("runId")]
    public string RunId { get; init; } = string.Empty;

    [JsonPropertyName("phaseSeq")]
    public long PhaseSeq { get; set; }

    [JsonPropertyName("entries")]
    public List<FileJournalEntry> Entries { get; init; } = new();
}

public sealed class FileJournalEntry
{
    [JsonPropertyName("seq")]
    public int Seq { get; init; }

    [JsonPropertyName("op")]
    public string Op { get; init; } = string.Empty;

    [JsonPropertyName("path")]
    public string Path { get; init; } = string.Empty;

    [JsonPropertyName("source")]
    public string? Source { get; init; }

    [JsonPropertyName("target")]
    public string Target { get; init; } = string.Empty;

    [JsonPropertyName("temp")]
    public string? Temp { get; init; }

    [JsonPropertyName("rollbackPath")]
    public string RollbackPath { get; init; } = string.Empty;

    [JsonPropertyName("beforeExists")]
    public bool BeforeExists { get; init; }

    [JsonPropertyName("beforeSize")]
    public long BeforeSize { get; init; }

    [JsonPropertyName("beforeSha256")]
    public string? BeforeSha256 { get; init; }

    [JsonPropertyName("afterSize")]
    public long AfterSize { get; init; }

    [JsonPropertyName("afterSha256")]
    public string? AfterSha256 { get; init; }

    [JsonPropertyName("state")]
    public string State { get; set; } = "planned";

    [JsonPropertyName("error")]
    public string? Error { get; set; }
}

public sealed class MigrationJournal
{
    [JsonPropertyName("schemaVersion")]
    public int SchemaVersion { get; init; } = 1;

    [JsonPropertyName("runId")]
    public string RunId { get; init; } = string.Empty;

    [JsonPropertyName("phaseSeq")]
    public long PhaseSeq { get; set; }

    [JsonPropertyName("currentCatalogSha256")]
    public string? CurrentCatalogSha256 { get; set; }

    [JsonPropertyName("newCatalogSha256")]
    public string? NewCatalogSha256 { get; set; }

    [JsonPropertyName("new")]
    public List<MigrationEntry> New { get; init; } = new();

    [JsonPropertyName("applied")]
    public List<MigrationEntry> Applied { get; init; } = new();

    [JsonPropertyName("state")]
    public string State { get; set; } = "planned";
}

public sealed class MigrationEntry
{
    [JsonPropertyName("seq")]
    public int Seq { get; init; }

    [JsonPropertyName("path")]
    public string Path { get; init; } = string.Empty;

    [JsonPropertyName("size")]
    public long Size { get; init; }

    [JsonPropertyName("sha256")]
    public string Sha256 { get; init; } = string.Empty;

    [JsonPropertyName("state")]
    public string State { get; set; } = "pending";
}
