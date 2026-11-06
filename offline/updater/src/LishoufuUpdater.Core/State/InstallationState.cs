namespace Lishoufu.Updater.Core.State;

public sealed record InstallationState(
    string ProductVersion,
    long ReleaseSequence,
    string InstallRoot,
    string DataRoot);
