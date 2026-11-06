namespace Lishoufu.Updater.Core.Validation;

/// <summary>
/// Approved D08/D09 limits from offline/config/off-07-decision-freeze.json.
/// These are code constants, not runtime-configurable values. A package that
/// exceeds them must stop the build/release; the limits must not be enlarged
/// automatically at runtime.
/// </summary>
public static class PackageLimits
{
    public const long MaxManifestBytes = 8L * 1024 * 1024;
    public const long MaxSha256SumsBytes = 8L * 1024 * 1024;
    public const long MaxTopJournalBytes = 2L * 1024 * 1024;
    public const long MaxFileJournalBytes = 16L * 1024 * 1024;
    public const long MaxMigrationJournalBytes = 2L * 1024 * 1024;
    public const long MaxTopPrevJournalBytes = 2L * 1024 * 1024;
    public const long MaxFilePrevJournalBytes = 16L * 1024 * 1024;
    public const long MaxMigrationPrevJournalBytes = 2L * 1024 * 1024;

    public const int MaxZipEntries = 20_000;
    public const long MaxSingleFileUncompressedBytes = 1L * 1024 * 1024 * 1024;
    public const long MaxTotalUncompressedBytes = 4L * 1024 * 1024 * 1024;
    public const int MaxCompressionRatio = 100;
    public const long MaxArchiveBytes = 2L * 1024 * 1024 * 1024;
    public const bool Zip64Allowed = false;
}
