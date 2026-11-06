using System.Diagnostics;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Platform;

namespace Lishoufu.Updater.Core.Backup;

public sealed record BackupResult(
    string ContainerPath,
    string ContainerSha256,
    string Mode,
    int Files,
    long ContainerSize,
    string RawJson,
    IReadOnlyList<string>? RecipientTypes = null);

public sealed record BackupVerifyResult(
    string ContainerPath,
    bool Verified,
    string RecipientType,
    string PayloadSha256,
    long ContainerSize,
    int Files,
    bool DatabaseDumpPresent,
    string RawJson,
    IReadOnlyList<string>? ContainerRecipientTypes = null);

public interface IBackupInvoker
{
    Task<BackupResult> RunAsync(
        string installRoot,
        string dataRoot,
        string outputContainer,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);

    Task<BackupVerifyResult> VerifyAsync(
        string installRoot,
        string dataRoot,
        string containerPath,
        TimeSpan timeout,
        CancellationToken cancellationToken = default);
}

public sealed class PowerShellBackupInvoker : IBackupInvoker
{
    private readonly string _scriptPath;
    private readonly string _powershellExe;
    private readonly string? _vendorRecipientFile;
    private readonly string? _vendorPublicKeysFile;
    private readonly string? _recoveryPassphraseFile;
    private readonly bool _requirePortableVendor;

    public PowerShellBackupInvoker(
        string scriptPath,
        string allowedScriptRoot,
        IReadOnlyCollection<string> allowedScriptNames,
        string? powershellExe = null,
        string? vendorRecipientFile = null,
        string? vendorPublicKeysFile = null,
        string? recoveryPassphraseFile = null,
        bool requirePortableVendor = false)
    {
        _scriptPath = ValidateScript(scriptPath, allowedScriptRoot, allowedScriptNames);
        _powershellExe = powershellExe ?? SystemToolPaths.WindowsPowerShell;
        if (!Path.IsPathRooted(_powershellExe))
        {
            throw new BackupInvocationException("PowerShell executable must be an absolute path");
        }

        SystemToolPaths.RequireFile(_powershellExe);
        _requirePortableVendor = requirePortableVendor;
        _vendorRecipientFile = ValidateOptionalFile(vendorRecipientFile, "vendor recipient");
        _vendorPublicKeysFile = ValidateOptionalFile(vendorPublicKeysFile, "vendor public keys");
        _recoveryPassphraseFile = ValidateOptionalFile(recoveryPassphraseFile, "recovery passphrase");
        if (_requirePortableVendor
            && (_vendorRecipientFile is null || _vendorPublicKeysFile is null))
        {
            throw new BackupInvocationException(
                "portable vendor backup requires vendor recipient and public-keys files");
        }
    }

    private static string ValidateScript(
        string scriptPath,
        string allowedScriptRoot,
        IReadOnlyCollection<string> allowedScriptNames)
    {
        var fullPath = Path.GetFullPath(scriptPath);
        var root = Path.GetFullPath(allowedScriptRoot)
            .TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)
            + Path.DirectorySeparatorChar;
        if (!fullPath.StartsWith(root, StringComparison.OrdinalIgnoreCase))
        {
            throw new BackupInvocationException("backup script is outside the allowed root");
        }

        var name = Path.GetFileName(fullPath);
        if (!allowedScriptNames.Contains(name, StringComparer.OrdinalIgnoreCase))
        {
            throw new BackupInvocationException($"backup script is not allowlisted: {name}");
        }

        if (!File.Exists(fullPath))
        {
            throw new BackupInvocationException($"backup script is missing: {fullPath}");
        }

        if ((File.GetAttributes(fullPath) & FileAttributes.ReparsePoint) != 0)
        {
            throw new BackupInvocationException("backup script is a reparse point");
        }

        return fullPath;
    }

    public async Task<BackupResult> RunAsync(
        string installRoot,
        string dataRoot,
        string outputContainer,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        if (!File.Exists(_scriptPath))
        {
            throw new BackupInvocationException($"backup script is missing: {_scriptPath}");
        }

        var output = Path.GetFullPath(outputContainer);
        var outputDirectory = Path.GetDirectoryName(output) ?? ".";
        Directory.CreateDirectory(outputDirectory);
        if (File.Exists(output))
        {
            throw new BackupInvocationException($"backup container already exists: {output}");
        }

        var psi = new ProcessStartInfo(_powershellExe)
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };
        psi.ArgumentList.Add("-NoProfile");
        psi.ArgumentList.Add("-NonInteractive");
        psi.ArgumentList.Add("-ExecutionPolicy");
        psi.ArgumentList.Add("Bypass");
        psi.ArgumentList.Add("-File");
        psi.ArgumentList.Add(_scriptPath);
        psi.ArgumentList.Add("-InstallRoot");
        psi.ArgumentList.Add(Path.GetFullPath(installRoot));
        psi.ArgumentList.Add("-DataRoot");
        psi.ArgumentList.Add(Path.GetFullPath(dataRoot));
        psi.ArgumentList.Add("-Out");
        psi.ArgumentList.Add(output);
        if (_vendorRecipientFile is not null)
        {
            psi.ArgumentList.Add("-VendorRecipientFile");
            psi.ArgumentList.Add(_vendorRecipientFile);
        }

        if (_vendorPublicKeysFile is not null)
        {
            psi.ArgumentList.Add("-VendorPublicKeysFile");
            psi.ArgumentList.Add(_vendorPublicKeysFile);
        }

        if (_recoveryPassphraseFile is not null)
        {
            psi.ArgumentList.Add("-RecoveryPassphraseFile");
            psi.ArgumentList.Add(_recoveryPassphraseFile);
        }

        psi.ArgumentList.Add("-Json");

        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeoutCts.CancelAfter(timeout);
        using var process = new Process { StartInfo = psi };
        process.Start();
        var stdoutTask = process.StandardOutput.ReadToEndAsync(timeoutCts.Token);
        var stderrTask = process.StandardError.ReadToEndAsync(timeoutCts.Token);
        try
        {
            await process.WaitForExitAsync(timeoutCts.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            TryKill(process);
            throw new BackupInvocationException("backup timed out", new TimeoutException());
        }

        var stdout = (await stdoutTask.ConfigureAwait(false)).Trim();
        var stderr = (await stderrTask.ConfigureAwait(false)).Trim();
        if (process.ExitCode != 0)
        {
            throw new BackupInvocationException(
                $"backup failed with exit code {process.ExitCode}: {stderr}");
        }

        return ValidateResult(stdout, output, _requirePortableVendor);
    }

    public async Task<BackupVerifyResult> VerifyAsync(
        string installRoot,
        string dataRoot,
        string containerPath,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        var container = Path.GetFullPath(containerPath);
        if (!File.Exists(container))
        {
            throw new BackupInvocationException($"backup container is missing: {container}");
        }

        var psi = NewPowerShellStartInfo();
        psi.ArgumentList.Add("-InstallRoot");
        psi.ArgumentList.Add(Path.GetFullPath(installRoot));
        psi.ArgumentList.Add("-DataRoot");
        psi.ArgumentList.Add(Path.GetFullPath(dataRoot));
        psi.ArgumentList.Add("-Verify");
        psi.ArgumentList.Add("-Container");
        psi.ArgumentList.Add(container);
        psi.ArgumentList.Add("-Json");
        var stdout = await RunPowerShellAsync(psi, timeout, "backup verify", cancellationToken)
            .ConfigureAwait(false);
        var result = ValidateVerifyResult(stdout, container);
        var recipientTypes = BackupContainerInspector.ReadRecipientTypes(container);
        if (_requirePortableVendor
            && !recipientTypes.Contains("vendor-x25519", StringComparer.Ordinal))
        {
            throw new BackupInvocationException("verified backup container has no vendor-x25519 recipient");
        }

        return result with { ContainerRecipientTypes = recipientTypes };
    }

    public static BackupVerifyResult ValidateVerifyResult(string json, string expectedContainer)
    {
        JsonDocument document;
        try
        {
            document = JsonDocument.Parse(json);
        }
        catch (JsonException ex)
        {
            throw new BackupInvocationException("backup verify output is not valid JSON", ex);
        }

        using (document)
        {
            var root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object
                || !root.TryGetProperty("ok", out var ok) || ok.ValueKind != JsonValueKind.True
                || !root.TryGetProperty("verified", out var verified) || verified.ValueKind != JsonValueKind.True)
            {
                throw new BackupInvocationException("backup verify did not set ok=true/verified=true");
            }

            var container = root.TryGetProperty("container", out var c) ? c.GetString() : null;
            if (string.IsNullOrWhiteSpace(container)
                || !string.Equals(
                    Path.GetFullPath(container),
                    Path.GetFullPath(expectedContainer),
                    StringComparison.OrdinalIgnoreCase))
            {
                throw new BackupInvocationException("backup verify container path mismatch");
            }

            var recipientType = root.TryGetProperty("recipientType", out var rt) ? rt.GetString() : null;
            var payloadSha = root.TryGetProperty("payloadSha256", out var ps) ? ps.GetString() : null;
            var containerSize = root.TryGetProperty("containerSize", out var cs) && cs.TryGetInt64(out var size)
                ? size
                : -1;
            var files = root.TryGetProperty("files", out var f) && f.TryGetInt32(out var fileCount)
                ? fileCount
                : -1;
            var dumpPresent = root.TryGetProperty("databaseDumpPresent", out var d)
                && d.ValueKind == JsonValueKind.True;
            if (string.IsNullOrWhiteSpace(recipientType)
                || payloadSha is not { Length: 64 }
                || containerSize < 0 || files < 0 || !dumpPresent)
            {
                throw new BackupInvocationException("backup verify result is incomplete");
            }

            return new BackupVerifyResult(
                Path.GetFullPath(expectedContainer),
                true,
                recipientType,
                payloadSha,
                containerSize,
                files,
                true,
                json);
        }
    }

    public static BackupResult ValidateResult(
        string json,
        string expectedContainer,
        bool requirePortableVendor = false)
    {
        JsonDocument document;
        try
        {
            document = JsonDocument.Parse(json);
        }
        catch (JsonException ex)
        {
            throw new BackupInvocationException("backup output is not valid JSON", ex);
        }

        using (document)
        {
            var root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object
                || !root.TryGetProperty("ok", out var ok) || ok.ValueKind != JsonValueKind.True)
            {
                throw new BackupInvocationException("backup output did not set ok=true");
            }

            var container = root.TryGetProperty("container", out var containerElement)
                ? containerElement.GetString()
                : null;
            var hash = root.TryGetProperty("containerSha256", out var hashElement)
                ? hashElement.GetString()?.ToLowerInvariant()
                : null;
            var mode = root.TryGetProperty("mode", out var modeElement) ? modeElement.GetString() : null;
            var files = root.TryGetProperty("files", out var filesElement) && filesElement.TryGetInt32(out var f)
                ? f
                : -1;
            var size = root.TryGetProperty("containerSize", out var sizeElement) && sizeElement.TryGetInt64(out var s)
                ? s
                : -1;
            if (string.IsNullOrWhiteSpace(container)
                || !string.Equals(Path.GetFullPath(container), Path.GetFullPath(expectedContainer), StringComparison.OrdinalIgnoreCase))
            {
                throw new BackupInvocationException("backup output container path mismatch");
            }

            if (hash is null || hash.Length != 64 || hash.Any(c => !(c is >= '0' and <= '9' or >= 'a' and <= 'f')))
            {
                throw new BackupInvocationException("backup output containerSha256 is invalid");
            }

            if (!string.Equals(mode, "portable", StringComparison.Ordinal))
            {
                throw new BackupInvocationException("backup output must be portable");
            }

            var recipientTypes = new List<string>();
            if (root.TryGetProperty("recipients", out var recipientsElement)
                && recipientsElement.ValueKind == JsonValueKind.Array)
            {
                foreach (var recipient in recipientsElement.EnumerateArray())
                {
                    if (recipient.ValueKind == JsonValueKind.Object
                        && recipient.TryGetProperty("type", out var typeElement)
                        && typeElement.GetString() is { Length: > 0 } type)
                    {
                        recipientTypes.Add(type);
                    }
                }
            }

            if (requirePortableVendor
                && !recipientTypes.Contains("vendor-x25519", StringComparer.Ordinal))
            {
                throw new BackupInvocationException("backup has no vendor-x25519 recipient");
            }

            if (!File.Exists(expectedContainer))
            {
                throw new BackupInvocationException("backup container is missing");
            }

            var actualHash = ComputeFileSha256(expectedContainer);
            if (!string.Equals(actualHash, hash, StringComparison.Ordinal))
            {
                throw new BackupInvocationException("backup container SHA-256 mismatch");
            }

            var actualSize = new FileInfo(expectedContainer).Length;
            if (size != actualSize)
            {
                throw new BackupInvocationException("backup container size mismatch");
            }

            if (files < 0)
            {
                throw new BackupInvocationException("backup output files is invalid");
            }

            return new BackupResult(
                Path.GetFullPath(expectedContainer),
                hash,
                mode!,
                files,
                actualSize,
                json,
                recipientTypes);
        }
    }

    private ProcessStartInfo NewPowerShellStartInfo()
    {
        var psi = new ProcessStartInfo(_powershellExe)
        {
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            CreateNoWindow = true,
        };
        psi.ArgumentList.Add("-NoProfile");
        psi.ArgumentList.Add("-NonInteractive");
        psi.ArgumentList.Add("-ExecutionPolicy");
        psi.ArgumentList.Add("Bypass");
        psi.ArgumentList.Add("-File");
        psi.ArgumentList.Add(_scriptPath);
        return psi;
    }

    private static async Task<string> RunPowerShellAsync(
        ProcessStartInfo psi,
        TimeSpan timeout,
        string operation,
        CancellationToken cancellationToken)
    {
        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeoutCts.CancelAfter(timeout);
        using var process = new Process { StartInfo = psi };
        process.Start();
        var stdoutTask = process.StandardOutput.ReadToEndAsync(timeoutCts.Token);
        var stderrTask = process.StandardError.ReadToEndAsync(timeoutCts.Token);
        try
        {
            await process.WaitForExitAsync(timeoutCts.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            TryKill(process);
            throw new BackupInvocationException(operation + " timed out", new TimeoutException());
        }

        var stdout = (await stdoutTask.ConfigureAwait(false)).Trim();
        var stderr = (await stderrTask.ConfigureAwait(false)).Trim();
        if (process.ExitCode != 0)
        {
            throw new BackupInvocationException(
                $"{operation} failed with exit code {process.ExitCode}: {stderr}");
        }

        return stdout;
    }

    private static string? ValidateOptionalFile(string? path, string label)
    {
        if (string.IsNullOrWhiteSpace(path))
        {
            return null;
        }

        var full = Path.GetFullPath(path);
        if (!File.Exists(full))
        {
            throw new BackupInvocationException($"{label} file is missing: {full}");
        }

        return full;
    }

    private static string ComputeFileSha256(string path)
    {
        using var stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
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

public sealed class BackupInvocationException : Exception
{
    public BackupInvocationException(string message)
        : base(message)
    {
    }

    public BackupInvocationException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
