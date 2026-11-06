namespace Lishoufu.Updater.Core.Platform;

/// <summary>
/// Fixed Windows system tool paths. Runtime services must not resolve
/// privileged executables through PATH.
/// </summary>
public static class SystemToolPaths
{
    public static string WindowsDirectory =>
        Environment.GetFolderPath(Environment.SpecialFolder.Windows) is { Length: > 0 } windows
            ? windows
            : throw new PlatformToolException("Windows directory is unavailable");

    public static string WindowsPowerShell =>
        Path.Combine(WindowsDirectory, "System32", "WindowsPowerShell", "v1.0", "powershell.exe");

    public static string Icacls =>
        Path.Combine(WindowsDirectory, "System32", "icacls.exe");

    public static string MySqlClient(string installRoot) =>
        Path.Combine(Path.GetFullPath(installRoot), "server", "mysql", "bin", "mysql.exe");

    public static string MySqlDump(string installRoot) =>
        Path.Combine(Path.GetFullPath(installRoot), "server", "mysql", "bin", "mysqldump.exe");

    public static void RequireFile(string path)
    {
        if (!File.Exists(path))
        {
            throw new PlatformToolException($"required tool is missing: {path}");
        }
    }
}

public sealed class PlatformToolException : Exception
{
    public PlatformToolException(string message)
        : base(message)
    {
    }

    public PlatformToolException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
