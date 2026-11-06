using System.Buffers.Binary;
using System.Text;
using System.Text.Json;

namespace Lishoufu.Updater.Core.Backup;

public static class BackupContainerInspector
{
    private static readonly byte[] Magic = Encoding.ASCII.GetBytes("LSFBAK1\n");
    private const int MaxHeaderBytes = 1024 * 1024;

    public static IReadOnlyList<string> ReadRecipientTypes(string path)
    {
        var fullPath = Path.GetFullPath(path);
        var info = new FileInfo(fullPath);
        if (!info.Exists || info.Length < Magic.Length + 4)
        {
            throw new BackupInvocationException("backup container is missing or too short");
        }

        using var stream = File.OpenRead(fullPath);
        var magic = new byte[Magic.Length];
        stream.ReadExactly(magic);
        if (!magic.AsSpan().SequenceEqual(Magic))
        {
            throw new BackupInvocationException("backup container magic is invalid");
        }

        var lengthBytes = new byte[4];
        stream.ReadExactly(lengthBytes);
        var length = BinaryPrimitives.ReadInt32BigEndian(lengthBytes);
        if (length < 2 || length > MaxHeaderBytes || stream.Position + length > info.Length)
        {
            throw new BackupInvocationException("backup container header length is invalid");
        }

        var headerBytes = new byte[length];
        stream.ReadExactly(headerBytes);
        JsonDocument document;
        try
        {
            document = JsonDocument.Parse(headerBytes);
        }
        catch (JsonException ex)
        {
            throw new BackupInvocationException("backup container header is not valid JSON", ex);
        }

        using (document)
        {
            var root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object
                || !root.TryGetProperty("format", out var format)
                || !string.Equals(format.GetString(), "lsf-offline-backup", StringComparison.Ordinal)
                || !root.TryGetProperty("version", out var version)
                || !version.TryGetInt32(out var versionNumber)
                || versionNumber != 1
                || !root.TryGetProperty("recipients", out var recipients)
                || recipients.ValueKind != JsonValueKind.Array)
            {
                throw new BackupInvocationException("backup container header is invalid");
            }

            var types = new List<string>();
            foreach (var recipient in recipients.EnumerateArray())
            {
                if (recipient.ValueKind != JsonValueKind.Object
                    || !recipient.TryGetProperty("type", out var typeElement)
                    || typeElement.GetString() is not { Length: > 0 } type)
                {
                    throw new BackupInvocationException("backup recipient is invalid");
                }

                types.Add(type);
            }

            if (types.Count == 0)
            {
                throw new BackupInvocationException("backup container has no recipients");
            }

            return types;
        }
    }
}
