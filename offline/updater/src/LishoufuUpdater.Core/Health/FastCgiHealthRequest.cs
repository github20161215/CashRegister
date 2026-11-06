using System.Buffers.Binary;
using System.Text;

namespace Lishoufu.Updater.Core.Health;

/// <summary>
/// Builds the approved FastCGI RESPONDER health request from a parameter table.
/// The 539-byte golden vector is kept in the test data and must be compared
/// byte-for-byte by tests; the runtime does not hardcode the request bytes.
/// </summary>
public static class FastCgiHealthRequest
{
    public const string DefaultInstallRoot = @"C:\Lishoufu";

    public static byte[] Build(string installRoot)
    {
        var root = installRoot.TrimEnd('\\', '/').Replace('/', '\\');
        var documentRoot = root + @"\server\backend\web";
        var scriptFilename = documentRoot + @"\index.php";

        var parameters = new (string Name, string Value)[]
        {
            ("QUERY_STRING", "r=tblgoods/ping"),
            ("REQUEST_METHOD", "GET"),
            ("CONTENT_TYPE", string.Empty),
            ("CONTENT_LENGTH", "0"),
            ("SCRIPT_NAME", "/index.php"),
            ("REQUEST_URI", "/index.php?r=tblgoods/ping"),
            ("DOCUMENT_URI", "/index.php"),
            ("DOCUMENT_ROOT", documentRoot),
            ("SERVER_PROTOCOL", "HTTP/1.1"),
            ("REQUEST_SCHEME", "http"),
            ("GATEWAY_INTERFACE", "CGI/1.1"),
            ("SERVER_SOFTWARE", "LishoufuUpgradeRecovery/1.0"),
            ("REMOTE_ADDR", "127.0.0.1"),
            ("REMOTE_PORT", "0"),
            ("SERVER_ADDR", "127.0.0.1"),
            ("SERVER_PORT", "9000"),
            ("SERVER_NAME", "127.0.0.1"),
            ("REDIRECT_STATUS", "200"),
            ("SCRIPT_FILENAME", scriptFilename),
        };

        var paramsBody = EncodeParameters(parameters);
        var output = new List<byte>(539);
        WriteRecord(output, type: 1, requestId: 1, body: new byte[] { 0, 1, 0, 0, 0, 0, 0, 0 });
        WriteRecord(output, type: 4, requestId: 1, body: paramsBody);
        WriteRecord(output, type: 4, requestId: 1, body: Array.Empty<byte>());
        WriteRecord(output, type: 5, requestId: 1, body: Array.Empty<byte>());
        return output.ToArray();
    }

    public static byte[] EncodeParameters(IReadOnlyList<(string Name, string Value)> parameters)
    {
        using var stream = new MemoryStream();
        foreach (var (name, value) in parameters)
        {
            var nameBytes = Encoding.UTF8.GetBytes(name);
            var valueBytes = Encoding.UTF8.GetBytes(value);
            WriteLength(stream, nameBytes.Length);
            WriteLength(stream, valueBytes.Length);
            stream.Write(nameBytes);
            stream.Write(valueBytes);
        }

        return stream.ToArray();
    }

    private static void WriteLength(Stream stream, int length)
    {
        if (length < 128)
        {
            stream.WriteByte((byte)length);
            return;
        }

        Span<byte> buffer = stackalloc byte[4];
        BinaryPrimitives.WriteUInt32BigEndian(buffer, (uint)length | 0x80000000u);
        stream.Write(buffer);
    }

    private static void WriteRecord(List<byte> output, byte type, ushort requestId, byte[] body)
    {
        if (body.Length > ushort.MaxValue)
        {
            throw new ArgumentException("FastCGI record body too large", nameof(body));
        }

        output.Add(1);
        output.Add(type);
        var header = new byte[6];
        BinaryPrimitives.WriteUInt16BigEndian(header.AsSpan(0, 2), requestId);
        BinaryPrimitives.WriteUInt16BigEndian(header.AsSpan(2, 2), (ushort)body.Length);
        header[4] = 0;
        header[5] = 0;
        output.AddRange(header);
        output.AddRange(body);
    }
}
