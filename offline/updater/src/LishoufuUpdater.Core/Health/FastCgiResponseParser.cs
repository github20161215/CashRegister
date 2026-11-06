using System.Buffers.Binary;
using System.Text;
using System.Text.Json;

namespace Lishoufu.Updater.Core.Health;

public sealed record FastCgiHealthResponse(
    int HttpStatus,
    bool JsonSuccess,
    string JsonMessage,
    uint AppStatus,
    uint ProtocolStatus,
    string Body);

public static class FastCgiResponseParser
{
    public const int MaxResponseBytes = 64 * 1024;

    public static FastCgiHealthResponse Parse(ReadOnlySpan<byte> records)
    {
        using var stdout = new MemoryStream();
        uint appStatus = uint.MaxValue;
        uint protocolStatus = uint.MaxValue;
        var sawEnd = false;
        var offset = 0;
        while (offset < records.Length)
        {
            if (records.Length - offset < 8)
            {
                throw new HealthProbeException("truncated FastCGI record header");
            }

            var version = records[offset];
            var type = records[offset + 1];
            var requestId = BinaryPrimitives.ReadUInt16BigEndian(records.Slice(offset + 2, 2));
            var contentLength = BinaryPrimitives.ReadUInt16BigEndian(records.Slice(offset + 4, 2));
            var paddingLength = records[offset + 6];
            offset += 8;
            if (version != 1 || requestId != 1)
            {
                throw new HealthProbeException("unexpected FastCGI version/requestId");
            }

            if (records.Length - offset < contentLength + paddingLength)
            {
                throw new HealthProbeException("truncated FastCGI record body");
            }

            var content = records.Slice(offset, contentLength);
            offset += contentLength + paddingLength;

            if (type == 6)
            {
                if (stdout.Length + contentLength > MaxResponseBytes)
                {
                    throw new HealthProbeException("FastCGI response exceeds 64 KiB");
                }

                stdout.Write(content);
            }
            else if (type == 3)
            {
                if (contentLength != 8 || sawEnd)
                {
                    throw new HealthProbeException("invalid FastCGI END_REQUEST");
                }

                appStatus = BinaryPrimitives.ReadUInt32BigEndian(content.Slice(0, 4));
                protocolStatus = BinaryPrimitives.ReadUInt32BigEndian(content.Slice(4, 4));
                sawEnd = true;
            }
            else if (type != 6)
            {
                // Ignore unknown management records; STDOUT/END_REQUEST are required.
            }
        }

        if (!sawEnd)
        {
            throw new HealthProbeException("FastCGI END_REQUEST is missing");
        }

        var bytes = stdout.ToArray();
        var (headers, body) = SplitCgiResponse(bytes);
        var status = ParseStatus(headers);
        using var json = JsonDocument.Parse(body);
        var root = json.RootElement;
        var success = root.TryGetProperty("success", out var successElement)
            && successElement.ValueKind == JsonValueKind.True;
        var message = root.TryGetProperty("message", out var messageElement)
            ? messageElement.GetString() ?? string.Empty
            : string.Empty;
        return new FastCgiHealthResponse(status, success, message, appStatus, protocolStatus, body);
    }

    private static (string Headers, string Body) SplitCgiResponse(ReadOnlySpan<byte> bytes)
    {
        var text = new UTF8Encoding(false, true).GetString(bytes);
        var separator = text.IndexOf("\r\n\r\n", StringComparison.Ordinal);
        if (separator < 0)
        {
            separator = text.IndexOf("\n\n", StringComparison.Ordinal);
            if (separator < 0)
            {
                throw new HealthProbeException("CGI response has no header separator");
            }

            return (text[..separator], text[(separator + 2)..]);
        }

        return (text[..separator], text[(separator + 4)..]);
    }

    private static int ParseStatus(string headers)
    {
        foreach (var line in headers.Split(new[] { "\r\n", "\n" }, StringSplitOptions.None))
        {
            if (line.StartsWith("HTTP/", StringComparison.OrdinalIgnoreCase))
            {
                var parts = line.Split(' ', StringSplitOptions.RemoveEmptyEntries);
                if (parts.Length >= 2 && int.TryParse(parts[1], out var status))
                {
                    return status;
                }
            }

            if (line.StartsWith("Status:", StringComparison.OrdinalIgnoreCase))
            {
                var value = line["Status:".Length..].Trim();
                var code = value.Split(' ', StringSplitOptions.RemoveEmptyEntries).FirstOrDefault();
                if (int.TryParse(code, out var status))
                {
                    return status;
                }
            }
        }

        // CGI defaults to 200 when no Status header is emitted.
        return 200;
    }
}

public sealed class HealthProbeException : Exception
{
    public HealthProbeException(string message)
        : base(message)
    {
    }

    public HealthProbeException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
