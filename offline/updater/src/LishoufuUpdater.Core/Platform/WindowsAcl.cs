using System.Diagnostics;

namespace Lishoufu.Updater.Core.Platform;

public static class WindowsAcl
{
    public static void RestrictToSystemAndAdministrators(string path)
    {
        if (!OperatingSystem.IsWindows())
        {
            throw new PlatformToolException("ACL restriction requires Windows");
        }

        var psi = new ProcessStartInfo(SystemToolPaths.Icacls)
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };
        psi.ArgumentList.Add(path);
        psi.ArgumentList.Add("/inheritance:r");
        psi.ArgumentList.Add("/grant:r");
        psi.ArgumentList.Add("*S-1-5-18:F");
        psi.ArgumentList.Add("*S-1-5-32-544:F");
        psi.ArgumentList.Add("/C");
        using var process = new Process { StartInfo = psi };
        try
        {
            process.Start();
        }
        catch (Exception ex)
        {
            throw new PlatformToolException("cannot start icacls: " + ex.Message, ex);
        }

        process.WaitForExit();
        if (process.ExitCode != 0)
        {
            throw new PlatformToolException("cannot restrict file ACL: " + path);
        }
    }
}
