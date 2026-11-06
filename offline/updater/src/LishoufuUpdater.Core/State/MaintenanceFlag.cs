using System.Text;
using System.Text.Json;

namespace Lishoufu.Updater.Core.State;

public static class MaintenanceFlag
{
    public static void Create(string path, string runId, string token)
    {
        var fullPath = Path.GetFullPath(path);
        var directory = Path.GetDirectoryName(fullPath) ?? ".";
        Directory.CreateDirectory(directory);
        var temp = Path.Combine(directory, "." + Path.GetFileName(fullPath) + "." + Guid.NewGuid().ToString("N") + ".tmp");
        var json = JsonSerializer.Serialize(new
        {
            schemaVersion = 1,
            runId,
            token,
            createdAt = DateTimeOffset.Now.ToString("O"),
            pid = Environment.ProcessId,
        });
        try
        {
            using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            {
                var bytes = new UTF8Encoding(false).GetBytes(json);
                stream.Write(bytes);
                stream.Flush(flushToDisk: true);
            }

            File.Move(temp, fullPath, overwrite: false);
        }
        finally
        {
            try
            {
                if (File.Exists(temp))
                {
                    File.Delete(temp);
                }
            }
            catch
            {
                // Best-effort cleanup.
            }
        }
    }

    public static bool Exists(string path) => File.Exists(path);

    public static void DeleteIfToken(string path, string token)
    {
        if (!File.Exists(path))
        {
            return;
        }

        using var document = JsonDocument.Parse(File.ReadAllBytes(path));
        if (document.RootElement.TryGetProperty("token", out var tokenElement)
            && string.Equals(tokenElement.GetString(), token, StringComparison.Ordinal))
        {
            File.Delete(path);
            return;
        }

        throw new InvalidOperationException("maintenance.flag token does not match");
    }
}
