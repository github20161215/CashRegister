namespace Lishoufu.Updater.Core.Services;

public static class ServiceNames
{
    public const string MySql = "LishoufuMySQL";
    public const string Php = "LishoufuPHP";
    public const string Web = "LishoufuWeb";
    public const string Svc = "LishoufuSvc";
    public const string PrintWorker = "LishoufuPrintWorker";
    public const string UpgradeRecovery = "LishoufuUpgradeRecovery";

    public static readonly string[] BusinessStartOrder =
    {
        Php, Web, Svc, PrintWorker,
    };

    public static readonly string[] UpgradeStopOrder =
    {
        PrintWorker, Web, Php, Svc,
    };
}

public enum LishoufuServiceState
{
    Missing,
    Stopped,
    StartPending,
    StopPending,
    Running,
    Paused,
    Unknown,
}

public sealed record ServiceSnapshot(string Name, LishoufuServiceState State);
