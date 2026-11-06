namespace Lishoufu.Updater.Core.State;

public static class AtomicFile
{
    public static void WriteNew(string path, ReadOnlySpan<byte> bytes)
    {
        var fullPath = Path.GetFullPath(path);
        var directory = Path.GetDirectoryName(fullPath) ?? ".";
        Directory.CreateDirectory(directory);
        var temp = Path.Combine(directory, "." + Path.GetFileName(fullPath) + "." + Guid.NewGuid().ToString("N") + ".tmp");
        try
        {
            using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            {
                stream.Write(bytes);
                stream.Flush(flushToDisk: true);
            }

            File.Move(temp, fullPath, overwrite: false);
        }
        finally
        {
            TryDelete(temp);
        }
    }

    public static void WriteReplace(string path, ReadOnlySpan<byte> bytes, string? previousPath = null)
    {
        var fullPath = Path.GetFullPath(path);
        var directory = Path.GetDirectoryName(fullPath) ?? ".";
        Directory.CreateDirectory(directory);
        if (!File.Exists(fullPath))
        {
            throw new IOException($"replace target does not exist: {fullPath}");
        }

        var temp = Path.Combine(directory, "." + Path.GetFileName(fullPath) + "." + Guid.NewGuid().ToString("N") + ".tmp");
        try
        {
            using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            {
                stream.Write(bytes);
                stream.Flush(flushToDisk: true);
            }

            if (previousPath is not null)
            {
                // Capture the previous image before replacing the live file.
                // File.Replace can leave the destination missing if the process
                // is killed mid-call, so keep an atomic rename path for the
                // journal and state files instead.
                var previousFullPath = Path.GetFullPath(previousPath);
                var previousDirectory = Path.GetDirectoryName(previousFullPath) ?? ".";
                Directory.CreateDirectory(previousDirectory);
                var previousTemp = Path.Combine(
                    previousDirectory,
                    "." + Path.GetFileName(previousFullPath) + "." + Guid.NewGuid().ToString("N") + ".tmp");
                try
                {
                    File.Copy(fullPath, previousTemp, overwrite: false);
                    File.Move(previousTemp, previousFullPath, overwrite: true);
                }
                finally
                {
                    TryDelete(previousTemp);
                }
            }

            File.Move(temp, fullPath, overwrite: true);
        }
        finally
        {
            TryDelete(temp);
        }
    }

    public static void WriteAtomic(string path, ReadOnlySpan<byte> bytes, string? previousPath = null)
    {
        if (File.Exists(path))
        {
            WriteReplace(path, bytes, previousPath);
        }
        else
        {
            WriteNew(path, bytes);
            if (previousPath is not null)
            {
                TryDelete(previousPath);
            }
        }
    }

    private static void TryDelete(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }
        }
        catch
        {
            // Best-effort temp cleanup.
        }
    }
}
