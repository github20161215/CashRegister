using System.Diagnostics;
using System.Text.RegularExpressions;
using Lishoufu.Updater.Core.Platform;
using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class PackageToolTests
{
    [Fact]
    public void KeygenRequiresTestOnlyAndRestrictsPrivateKeyAcl()
    {
        var root = Path.Combine(Path.GetTempPath(), "lishoufu-off07-keygen-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        try
        {
            var unmarked = Path.Combine(root, "unmarked");
            var unmarkedResult = RunTool("keygen", "--out-dir", unmarked);
            Assert.Equal(2, unmarkedResult.ExitCode);
            Assert.Contains("--test-only", unmarkedResult.Stderr, StringComparison.Ordinal);
            Assert.False(File.Exists(Path.Combine(unmarked, "manifest-private.key")));

            var keys = Path.Combine(root, "keys");
            var result = RunTool("keygen", "--test-only", "--out-dir", keys);
            Assert.Equal(0, result.ExitCode);
            var manifestKey = Path.Combine(keys, "manifest-private.key");
            var sumsKey = Path.Combine(keys, "sums-private.key");
            Assert.True(File.Exists(manifestKey));
            Assert.True(File.Exists(sumsKey));
            Assert.True(File.Exists(Path.Combine(keys, "key-ring.json")));

            foreach (var keyPath in new[] { manifestKey, sumsKey })
            {
                var acl = RunIcacls(keyPath);
                Assert.Equal(0, acl.ExitCode);
                Assert.Contains(Environment.UserName, acl.Stdout, StringComparison.OrdinalIgnoreCase);
                Assert.Contains("SYSTEM", acl.Stdout, StringComparison.OrdinalIgnoreCase);
                Assert.Equal(2, Regex.Matches(acl.Stdout, @"\(F\)").Count);
            }
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    private static (int ExitCode, string Stdout, string Stderr) RunTool(params string[] arguments)
    {
        var toolDirectory = Path.Combine(AppContext.BaseDirectory, "package-tool");
        var appHost = Path.Combine(toolDirectory, "LishoufuPackageTool.exe");
        var assembly = Path.Combine(toolDirectory, "LishoufuPackageTool.dll");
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

        using var process = Process.Start(psi)
            ?? throw new InvalidOperationException("cannot start package tool");
        var stdout = process.StandardOutput.ReadToEndAsync();
        var stderr = process.StandardError.ReadToEndAsync();
        process.WaitForExit(30_000);
        return (process.ExitCode, stdout.GetAwaiter().GetResult(), stderr.GetAwaiter().GetResult());
    }

    private static (int ExitCode, string Stdout) RunIcacls(string path)
    {
        var psi = new ProcessStartInfo(SystemToolPaths.Icacls)
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };
        psi.ArgumentList.Add(path);
        using var process = Process.Start(psi)
            ?? throw new InvalidOperationException("cannot start icacls");
        var stdout = process.StandardOutput.ReadToEndAsync();
        _ = process.StandardError.ReadToEndAsync();
        process.WaitForExit(30_000);
        return (process.ExitCode, stdout.GetAwaiter().GetResult());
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
}
