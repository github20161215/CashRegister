using System.Diagnostics;

namespace Lishoufu.Updater.Core.Locks;

public sealed class UpgradeControlLocks : IDisposable
{
    private FileStream? _upgradeLock;
    private FileStream? _restoreLock;

    private UpgradeControlLocks()
    {
    }

    public static UpgradeControlLocks Acquire(
        string upgradeDirectory,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        var root = Path.GetDirectoryName(Path.GetFullPath(upgradeDirectory))
            ?? throw new LockAcquisitionException("upgrade directory has no parent");
        return Acquire(upgradeDirectory, Path.Combine(root, "backups"), timeout, cancellationToken);
    }

    public static UpgradeControlLocks Acquire(
        string upgradeDirectory,
        string restoreLockDirectory,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        Directory.CreateDirectory(upgradeDirectory);
        Directory.CreateDirectory(restoreLockDirectory);
        var locks = new UpgradeControlLocks();
        try
        {
            locks._upgradeLock = AcquireOne(
                Path.Combine(upgradeDirectory, "upgrade-control.lock"),
                timeout,
                cancellationToken);
            locks._restoreLock = AcquireOne(
                Path.Combine(restoreLockDirectory, "restore-control.lock"),
                timeout,
                cancellationToken);
            return locks;
        }
        catch
        {
            locks.Dispose();
            throw;
        }
    }

    private static FileStream AcquireOne(string path, TimeSpan timeout, CancellationToken cancellationToken)
    {
        var stopwatch = Stopwatch.StartNew();
        while (true)
        {
            cancellationToken.ThrowIfCancellationRequested();
            try
            {
                return new FileStream(
                    path,
                    FileMode.OpenOrCreate,
                    FileAccess.ReadWrite,
                    FileShare.None,
                    bufferSize: 1,
                    FileOptions.WriteThrough);
            }
            catch (IOException) when (stopwatch.Elapsed < timeout)
            {
                Thread.Sleep(100);
            }
            catch (UnauthorizedAccessException) when (stopwatch.Elapsed < timeout)
            {
                Thread.Sleep(100);
            }

            if (stopwatch.Elapsed >= timeout)
            {
                throw new LockAcquisitionException($"timed out acquiring {Path.GetFileName(path)}");
            }
        }
    }

    public void Dispose()
    {
        _restoreLock?.Dispose();
        _restoreLock = null;
        _upgradeLock?.Dispose();
        _upgradeLock = null;
    }
}

public sealed class LockAcquisitionException : Exception
{
    public LockAcquisitionException(string message)
        : base(message)
    {
    }
}
