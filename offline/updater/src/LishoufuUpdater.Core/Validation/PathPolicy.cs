using System.Text.RegularExpressions;

namespace Lishoufu.Updater.Core.Validation;

/// <summary>
/// Strict path rules for update targets. All manifest paths use forward slashes
/// and are rooted at server/, web/ or cashier/ under the install root.
/// </summary>
public static partial class PathPolicy
{
    public static readonly string[] AllowedRoots = { "server", "web", "cashier" };

    private static readonly HashSet<string> ReservedDeviceNames = new(StringComparer.OrdinalIgnoreCase)
    {
        "CON", "PRN", "AUX", "NUL",
        "COM1", "COM2", "COM3", "COM4", "COM5", "COM6", "COM7", "COM8", "COM9",
        "LPT1", "LPT2", "LPT3", "LPT4", "LPT5", "LPT6", "LPT7", "LPT8", "LPT9",
    };

    [GeneratedRegex(@"[\x00-\x1f]", RegexOptions.CultureInvariant)]
    private static partial Regex ControlCharacters();

    public static void ValidateTargetPath(string path)
    {
        if (string.IsNullOrWhiteSpace(path))
        {
            throw new PathPolicyException("empty path");
        }

        if (path.Contains('\\', StringComparison.Ordinal))
        {
            throw new PathPolicyException($"backslash is not allowed: {path}");
        }

        if (path.Contains(':'))
        {
            throw new PathPolicyException($"drive/alternate stream is not allowed: {path}");
        }

        if (path.StartsWith("/", StringComparison.Ordinal) || path.StartsWith("//", StringComparison.Ordinal))
        {
            throw new PathPolicyException($"absolute path is not allowed: {path}");
        }

        if (path.EndsWith("/", StringComparison.Ordinal))
        {
            throw new PathPolicyException($"directory path is not allowed for a file: {path}");
        }

        if (ControlCharacters().IsMatch(path))
        {
            throw new PathPolicyException($"control character in path: {path}");
        }

        var segments = path.Split('/');
        if (segments.Length < 2)
        {
            throw new PathPolicyException($"path is not below an allowed root: {path}");
        }

        if (Array.IndexOf(AllowedRoots, segments[0]) < 0)
        {
            throw new PathPolicyException($"path root is not allowed: {path}");
        }

        foreach (var segment in segments)
        {
            if (segment.Length == 0)
            {
                throw new PathPolicyException($"empty path segment: {path}");
            }

            if (segment is "." or "..")
            {
                throw new PathPolicyException($"dot segment is not allowed: {path}");
            }

            if (segment.EndsWith(' ') || segment.EndsWith('.'))
            {
                throw new PathPolicyException($"trailing dot/space in path segment: {path}");
            }

            var baseName = segment.Split('.')[0];
            if (ReservedDeviceNames.Contains(baseName))
            {
                throw new PathPolicyException($"reserved Windows device name in path: {path}");
            }
        }
    }

    public static void ValidatePackagePath(string path)
    {
        if (string.Equals(path, "manifest.json", StringComparison.Ordinal)
            || string.Equals(path, "manifest.sig", StringComparison.Ordinal)
            || string.Equals(path, "SHA256SUMS", StringComparison.Ordinal)
            || string.Equals(path, "SHA256SUMS.sig", StringComparison.Ordinal))
        {
            return;
        }

        if (!path.StartsWith("payload/", StringComparison.Ordinal))
        {
            throw new PathPolicyException($"package path is outside payload/: {path}");
        }

        ValidateTargetPath(path["payload/".Length..]);
    }

    public static string ToPackagePath(string targetPath) => "payload/" + targetPath;

    public static string ResolveUnderRoot(string root, string relativePath)
    {
        ValidateTargetPath(relativePath);
        var fullRoot = Path.GetFullPath(root);
        var fullPath = Path.GetFullPath(Path.Combine(fullRoot, relativePath.Replace('/', Path.DirectorySeparatorChar)));
        var rootWithSeparator = fullRoot.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)
            + Path.DirectorySeparatorChar;

        if (!fullPath.StartsWith(rootWithSeparator, StringComparison.OrdinalIgnoreCase))
        {
            throw new PathPolicyException($"path escapes root: {relativePath}");
        }

        return fullPath;
    }

    public static string NormalizeTargetPath(string path)
    {
        ValidateTargetPath(path);
        return path;
    }
}

public sealed class PathPolicyException : Exception
{
    public PathPolicyException(string message)
        : base(message)
    {
    }
}
