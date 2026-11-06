using System.Diagnostics;
using System.Text;
using Lishoufu.Updater.Core.Config;
using Lishoufu.Updater.Core.Platform;

namespace Lishoufu.Updater.Core.Health;

/// <summary>
/// Temporary MySQL client configuration. The file contains the application
/// password, so it is ACL-restricted immediately after creation and deleted on
/// every Dispose path.
/// </summary>
public sealed class MySqlDefaultsFile : IDisposable
{
    private readonly string _path;

    private MySqlDefaultsFile(string path)
    {
        _path = path;
    }

    public string Path => _path;

    public static MySqlDefaultsFile Create(DatabaseConnection database, string runtimeDir)
    {
        if (database.User.Contains('\n') || database.User.Contains('\r')
            || database.Password.Contains('\n') || database.Password.Contains('\r'))
        {
            throw new DatabaseOperationException("MySQL credentials contain a newline");
        }

        Directory.CreateDirectory(runtimeDir);
        var path = System.IO.Path.Combine(runtimeDir, "mysql-" + Guid.NewGuid().ToString("N") + ".cnf");
        try
        {
            File.WriteAllText(path, BuildContent(database), new UTF8Encoding(false));
            WindowsAcl.RestrictToSystemAndAdministrators(path);
            return new MySqlDefaultsFile(path);
        }
        catch
        {
            TryDelete(path);
            throw;
        }
    }

    public void Dispose() => TryDelete(_path);

    private static string BuildContent(DatabaseConnection database)
    {
        static string Quote(string value) => "\"" + value.Replace("\\", "\\\\").Replace("\"", "\\\"") + "\"";
        return "[client]\n" +
               "host=127.0.0.1\n" +
               $"port={database.Port}\n" +
               $"user={Quote(database.User)}\n" +
               $"password={Quote(database.Password)}\n" +
               "default-character-set=utf8mb4\n";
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
            // Best-effort cleanup of a credential file.
        }
    }
}

public sealed record MySqlProcessResult(int ExitCode, string Stdout, string Stderr);

/// <summary>
/// Runs a fixed, absolute MySQL client executable with ArgumentList arguments
/// and optional file-backed stdin. Never uses a shell or caller-built command
/// line.
/// </summary>
public static class MySqlProcessRunner
{
    public static async Task<MySqlProcessResult> RunAsync(
        string executable,
        IReadOnlyList<string> arguments,
        string? stdinFile,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        if (!System.IO.Path.IsPathRooted(executable))
        {
            throw new DatabaseOperationException("MySQL executable must be an absolute path");
        }

        if (!File.Exists(executable))
        {
            throw new DatabaseOperationException($"MySQL executable is missing: {executable}");
        }

        if (stdinFile is not null && !File.Exists(stdinFile))
        {
            throw new DatabaseOperationException($"MySQL input file is missing: {stdinFile}");
        }

        var psi = new ProcessStartInfo(executable)
        {
            UseShellExecute = false,
            RedirectStandardInput = stdinFile is not null,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
            WorkingDirectory = System.IO.Path.GetDirectoryName(executable) ?? ".",
        };
        foreach (var argument in arguments)
        {
            psi.ArgumentList.Add(argument);
        }

        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeoutCts.CancelAfter(timeout);
        using var process = new Process { StartInfo = psi };
        process.Start();
        var stdoutTask = process.StandardOutput.ReadToEndAsync(timeoutCts.Token);
        var stderrTask = process.StandardError.ReadToEndAsync(timeoutCts.Token);

        if (stdinFile is not null)
        {
            try
            {
                await using var input = File.OpenRead(stdinFile);
                await input.CopyToAsync(process.StandardInput.BaseStream, timeoutCts.Token).ConfigureAwait(false);
                await process.StandardInput.BaseStream.FlushAsync(timeoutCts.Token).ConfigureAwait(false);
                process.StandardInput.Close();
            }
            catch (IOException) when (process.HasExited)
            {
                // The client may reject its arguments before reading stdin.
            }
            catch (OperationCanceledException)
            {
                TryKill(process);
                throw new DatabaseOperationException("MySQL input timed out", new TimeoutException());
            }
            catch (IOException ex)
            {
                TryKill(process);
                throw new DatabaseOperationException("cannot write MySQL input", ex);
            }
        }
        try
        {
            await process.WaitForExitAsync(timeoutCts.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            TryKill(process);
            throw new DatabaseOperationException("MySQL process timed out", new TimeoutException());
        }

        var stdout = await stdoutTask.ConfigureAwait(false);
        var stderr = await stderrTask.ConfigureAwait(false);
        return new MySqlProcessResult(process.ExitCode, stdout, stderr);
    }

    private static void TryKill(Process process)
    {
        try
        {
            if (!process.HasExited)
            {
                process.Kill(entireProcessTree: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }
}

public sealed class DatabaseOperationException : Exception
{
    public DatabaseOperationException(string message)
        : base(message)
    {
    }

    public DatabaseOperationException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
