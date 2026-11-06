using System.Security.Cryptography;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Package;
using Lishoufu.Updater.Core.Validation;

namespace Lishoufu.Updater.Core.Files;

public sealed class FileTransaction
{
    private readonly string _installRoot;
    private readonly string _rollbackRoot;
    private readonly JournalStore _journals;
    private readonly string _runId;
    private readonly Action<int>? _afterEntryCommitted;

    public FileTransaction(
        string installRoot,
        string dataRoot,
        string runId,
        JournalStore journals,
        Action<int>? afterEntryCommitted = null)
    {
        _installRoot = Path.GetFullPath(installRoot);
        _rollbackRoot = Path.GetFullPath(Path.Combine(dataRoot, "upgrade", "rollback", runId));
        _journals = journals;
        _runId = runId;
        _afterEntryCommitted = afterEntryCommitted;
    }

    public void Apply(VerifiedPackage package, UpgradeJournal top)
    {
        if (!string.Equals(top.RunId, _runId, StringComparison.Ordinal))
        {
            throw new FileTransactionException("top journal runId mismatch");
        }

        var files = BuildEntries(package, top);
        var filesExist = File.Exists(_journals.FilesPath);
        _journals.WriteFiles(files, initial: !filesExist);
        top.Phase = "files";
        top.PendingAction = "files";
        top.PhaseSeq++;
        top.UpdatedAt = DateTimeOffset.Now.ToString("O");
        _journals.WriteTop(top);

        try
        {
            foreach (var entry in files.Entries)
            {
                VerifyBeforeUnchanged(entry);
                if (entry.Op == "replace")
                {
                    ApplyReplace(package, files, top, entry);
                }
                else if (entry.Op == "delete")
                {
                    ApplyDelete(files, top, entry);
                }
                else
                {
                    throw new FileTransactionException($"unsupported file operation: {entry.Op}");
                }
            }

            top.Phase = "files-done";
            top.PendingAction = "none";
            top.PhaseSeq++;
            top.UpdatedAt = DateTimeOffset.Now.ToString("O");
            _journals.WriteTop(top);
        }
        catch (Exception ex)
        {
            try
            {
                Rollback(files, top);
            }
            catch (Exception rollbackEx)
            {
                throw new FileTransactionException(
                    "file transaction failed and rollback failed",
                    new AggregateException(ex, rollbackEx));
            }

            throw new FileTransactionException("file transaction failed; rollback completed: " + ex.Message, ex);
        }
    }

    /// <summary>
    /// Recovery path: inspect the file journal and roll every applied/pending
    /// entry back to its before image. This is intentionally conservative: an
    /// entry with no matching rollback copy and no matching before hash fails
    /// closed instead of guessing.
    /// </summary>
    public void Recover(UpgradeJournal top)
    {
        if (!string.Equals(top.RunId, _runId, StringComparison.Ordinal))
        {
            throw new FileTransactionException("top journal runId mismatch");
        }

        var files = _journals.ReadFiles();
        if (!string.Equals(files.RunId, _runId, StringComparison.Ordinal))
        {
            throw new FileTransactionException("file journal runId mismatch");
        }

        foreach (var entry in files.Entries.OrderByDescending(e => e.Seq))
        {
            if (entry.State == "rolledBack")
            {
                continue;
            }

            if (entry.State == "rollbackFailed")
            {
                throw new FileTransactionException($"previous rollback failed: {entry.Path}");
            }

            EnsureNoReparse(_installRoot, entry.Target);
            var current = ReadExisting(entry.Target);
            if (entry.BeforeExists)
            {
                if (File.Exists(entry.RollbackPath))
                {
                    var rollback = new FileInfo(entry.RollbackPath);
                    var rollbackHash = ComputeFileSha256(entry.RollbackPath);
                    if (rollback.Length != entry.BeforeSize
                        || !string.Equals(rollbackHash, entry.BeforeSha256, StringComparison.Ordinal))
                    {
                        throw new FileTransactionException($"rollback copy does not match before image: {entry.Path}");
                    }

                    var temp = entry.Target + $".lsf-recover-{entry.Seq}.tmp";
                    CopyVerified(entry.RollbackPath, temp, entry.BeforeSize, entry.BeforeSha256!);
                    if (File.Exists(entry.Target))
                    {
                        File.Replace(temp, entry.Target, null, ignoreMetadataErrors: true);
                    }
                    else
                    {
                        File.Move(temp, entry.Target, overwrite: false);
                    }
                }
                else if (!current.Exists
                         || current.Size != entry.BeforeSize
                         || !string.Equals(current.Sha256, entry.BeforeSha256, StringComparison.Ordinal))
                {
                    throw new FileTransactionException($"cannot recover {entry.Path}: before image and rollback copy are unavailable");
                }
            }
            else
            {
                if (Directory.Exists(entry.Target))
                {
                    throw new FileTransactionException($"cannot recover deleted-file target because it is a directory: {entry.Path}");
                }

                if (File.Exists(entry.Target))
                {
                    File.Delete(entry.Target);
                }
            }

            entry.State = "rolledBack";
            entry.Error = null;
        }

        files.PhaseSeq = top.PhaseSeq;
        _journals.WriteFiles(files);
        top.Phase = "rolled-back";
        top.PendingAction = "none";
        top.PhaseSeq++;
        top.UpdatedAt = DateTimeOffset.Now.ToString("O");
        _journals.WriteTop(top);
    }

    private FileJournal BuildEntries(VerifiedPackage package, UpgradeJournal top)
    {
        var entries = new List<FileJournalEntry>();
        var seq = 0;
        foreach (var file in package.Manifest.Payload)
        {
            seq++;
            var target = PathPolicy.ResolveUnderRoot(_installRoot, file.Path);
            EnsureNoReparse(_installRoot, target);
            var source = Path.Combine(
                package.ExtractedDirectory,
                PathPolicy.ToPackagePath(file.Path).Replace('/', Path.DirectorySeparatorChar));
            if (!File.Exists(source))
            {
                throw new FileTransactionException($"verified payload source is missing: {file.Path}");
            }

            var before = ReadExisting(target);
            entries.Add(new FileJournalEntry
            {
                Seq = seq,
                Op = "replace",
                Path = file.Path,
                Source = source,
                Target = target,
                Temp = target + $".lsf-upgrade-{_runId}-{seq}.tmp",
                RollbackPath = RollbackPathFor(file.Path),
                BeforeExists = before.Exists,
                BeforeSize = before.Size,
                BeforeSha256 = before.Sha256,
                AfterSize = file.Size,
                AfterSha256 = file.Sha256,
                State = "planned",
            });
        }

        foreach (var deletion in package.Manifest.Deletions)
        {
            seq++;
            var target = PathPolicy.ResolveUnderRoot(_installRoot, deletion.Path);
            EnsureNoReparse(_installRoot, target);
            var before = ReadExisting(target);
            if (!before.Exists || before.Size != deletion.Size
                || !string.Equals(before.Sha256, deletion.Sha256, StringComparison.Ordinal))
            {
                throw new FileTransactionException($"deletion target does not match manifest: {deletion.Path}");
            }

            entries.Add(new FileJournalEntry
            {
                Seq = seq,
                Op = "delete",
                Path = deletion.Path,
                Target = target,
                RollbackPath = RollbackPathFor(deletion.Path),
                BeforeExists = true,
                BeforeSize = before.Size,
                BeforeSha256 = before.Sha256,
                AfterSize = 0,
                AfterSha256 = null,
                State = "planned",
            });
        }

        return new FileJournal
        {
            RunId = _runId,
            PhaseSeq = top.PhaseSeq,
            Entries = entries,
        };
    }

    private void ApplyReplace(VerifiedPackage package, FileJournal files, UpgradeJournal top, FileJournalEntry entry)
    {
        if (entry.Source is null || entry.Temp is null || entry.AfterSha256 is null)
        {
            throw new FileTransactionException($"replace entry is incomplete: {entry.Path}");
        }

        CopyVerified(entry.Source, entry.Temp, entry.AfterSize, entry.AfterSha256);
        if (entry.BeforeExists)
        {
            CopyVerified(entry.Target, entry.RollbackPath, entry.BeforeSize, entry.BeforeSha256!);
        }

        entry.State = "pending";
        top.PendingAction = $"replace:{entry.Seq}";
        files.PhaseSeq = top.PhaseSeq;
        _journals.WriteFiles(files);
        _journals.WriteTop(top);

        if (entry.BeforeExists)
        {
            File.Replace(entry.Temp, entry.Target, destinationBackupFileName: null, ignoreMetadataErrors: true);
        }
        else
        {
            File.Move(entry.Temp, entry.Target, overwrite: false);
        }

        entry.State = "committed";
        top.PendingAction = "none";
        _journals.WriteFiles(files);
        _journals.WriteTop(top);
        _afterEntryCommitted?.Invoke(entry.Seq);
    }

    private void ApplyDelete(FileJournal files, UpgradeJournal top, FileJournalEntry entry)
    {
        CopyVerified(entry.Target, entry.RollbackPath, entry.BeforeSize, entry.BeforeSha256!);
        entry.State = "pending";
        top.PendingAction = $"delete:{entry.Seq}";
        files.PhaseSeq = top.PhaseSeq;
        _journals.WriteFiles(files);
        _journals.WriteTop(top);

        File.Delete(entry.Target);
        entry.State = "committed";
        top.PendingAction = "none";
        _journals.WriteFiles(files);
        _journals.WriteTop(top);
        _afterEntryCommitted?.Invoke(entry.Seq);
    }

    private void Rollback(FileJournal files, UpgradeJournal top)
    {
        foreach (var entry in files.Entries.OrderByDescending(e => e.Seq))
        {
            if (entry.State is not ("pending" or "committed" or "failed"))
            {
                continue;
            }

            try
            {
                if (entry.BeforeExists)
                {
                    if (!File.Exists(entry.RollbackPath))
                    {
                        throw new FileTransactionException($"rollback file is missing: {entry.RollbackPath}");
                    }

                    var temp = entry.Target + $".lsf-rollback-{entry.Seq}.tmp";
                    CopyVerified(entry.RollbackPath, temp, entry.BeforeSize, entry.BeforeSha256!);
                    if (File.Exists(entry.Target))
                    {
                        File.Replace(temp, entry.Target, null, ignoreMetadataErrors: true);
                    }
                    else
                    {
                        File.Move(temp, entry.Target, overwrite: false);
                    }
                }
                else
                {
                    if (File.Exists(entry.Target))
                    {
                        File.Delete(entry.Target);
                    }
                }

                entry.State = "rolledBack";
                entry.Error = null;
            }
            catch (Exception ex)
            {
                entry.State = "rollbackFailed";
                entry.Error = ex.Message;
                files.PhaseSeq = top.PhaseSeq;
                _journals.WriteFiles(files);
                top.Phase = "rollback-failed";
                top.PendingAction = "rollback";
                top.UpdatedAt = DateTimeOffset.Now.ToString("O");
                _journals.WriteTop(top);
                throw;
            }

            files.PhaseSeq = top.PhaseSeq;
            _journals.WriteFiles(files);
        }

        foreach (var entry in files.Entries.Where(e => e.State == "planned"))
        {
            entry.State = "rolledBack";
            entry.Error = null;
        }

        files.PhaseSeq = top.PhaseSeq;
        _journals.WriteFiles(files);
        top.Phase = "rolled-back";
        top.PendingAction = "none";
        top.PhaseSeq++;
        top.UpdatedAt = DateTimeOffset.Now.ToString("O");
        _journals.WriteTop(top);
    }

    private void VerifyBeforeUnchanged(FileJournalEntry entry)
    {
        if (entry.State != "planned")
        {
            throw new FileTransactionException($"file entry is not planned: {entry.Path}");
        }

        var current = ReadExisting(entry.Target);
        if (current.Exists != entry.BeforeExists
            || current.Size != entry.BeforeSize
            || !string.Equals(current.Sha256, entry.BeforeSha256, StringComparison.Ordinal))
        {
            throw new FileTransactionException($"target changed after planning: {entry.Path}");
        }
    }

    private string RollbackPathFor(string targetPath)
    {
        var path = Path.GetFullPath(Path.Combine(_rollbackRoot, targetPath.Replace('/', Path.DirectorySeparatorChar)));
        var root = _rollbackRoot.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)
            + Path.DirectorySeparatorChar;
        if (!path.StartsWith(root, StringComparison.OrdinalIgnoreCase))
        {
            throw new FileTransactionException($"rollback path escapes rollback root: {targetPath}");
        }

        return path;
    }

    private static (bool Exists, long Size, string? Sha256) ReadExisting(string path)
    {
        if (Directory.Exists(path))
        {
            throw new FileTransactionException($"target is a directory: {path}");
        }

        if (!File.Exists(path))
        {
            return (false, 0, null);
        }

        var attributes = File.GetAttributes(path);
        if ((attributes & FileAttributes.ReparsePoint) != 0)
        {
            throw new FileTransactionException($"target is a reparse point: {path}");
        }

        var info = new FileInfo(path);
        return (true, info.Length, ComputeFileSha256(path));
    }

    private static void CopyVerified(string source, string destination, long size, string sha256)
    {
        var directory = Path.GetDirectoryName(destination) ?? ".";
        Directory.CreateDirectory(directory);
        var temp = destination + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            using (var input = File.OpenRead(source))
            using (var output = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            using (var hash = IncrementalHash.CreateHash(HashAlgorithmName.SHA256))
            {
                var buffer = new byte[64 * 1024];
                long total = 0;
                while (true)
                {
                    var read = input.Read(buffer, 0, buffer.Length);
                    if (read == 0)
                    {
                        break;
                    }

                    total += read;
                    if (total > size)
                    {
                        throw new FileTransactionException($"copy exceeded expected size: {source}");
                    }

                    hash.AppendData(buffer, 0, read);
                    output.Write(buffer, 0, read);
                }

                if (total != size
                    || !string.Equals(Convert.ToHexString(hash.GetHashAndReset()).ToLowerInvariant(), sha256, StringComparison.Ordinal))
                {
                    throw new FileTransactionException($"copy hash/size mismatch: {source}");
                }
            }

            File.Move(temp, destination, overwrite: false);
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
                // Best-effort temp cleanup.
            }
        }
    }

    private static string ComputeFileSha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    internal static void EnsureNoReparse(
        string root,
        string target,
        Func<string, FileAttributes>? getAttributes = null)
    {
        getAttributes ??= File.GetAttributes;
        var rootFull = Path.GetFullPath(root);
        var targetFull = Path.GetFullPath(target);
        var relative = Path.GetRelativePath(rootFull, targetFull);
        if (relative.StartsWith("..", StringComparison.Ordinal) || Path.IsPathRooted(relative))
        {
            throw new FileTransactionException($"target escapes install root: {target}");
        }

        var rootAttributes = getAttributes(rootFull);
        if ((rootAttributes & FileAttributes.ReparsePoint) != 0)
        {
            throw new FileTransactionException($"install root is a reparse point: {rootFull}");
        }

        var current = rootFull;
        var segments = relative.Split(Path.DirectorySeparatorChar, StringSplitOptions.RemoveEmptyEntries);
        for (var i = 0; i < segments.Length; i++)
        {
            current = Path.Combine(current, segments[i]);
            if (!File.Exists(current) && !Directory.Exists(current))
            {
                continue;
            }

            var attributes = getAttributes(current);
            if ((attributes & FileAttributes.ReparsePoint) != 0)
            {
                throw new FileTransactionException($"reparse point in target path: {current}");
            }
        }
    }
}

public sealed class FileTransactionException : Exception
{
    public FileTransactionException(string message)
        : base(message)
    {
    }

    public FileTransactionException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
