using System.Net;
using System.Net.Sockets;

namespace Lishoufu.Updater.Core.Health;

public static class FastCgiHealthProbe
{
    public static async Task<FastCgiHealthResponse> ProbeAsync(
        string installRoot,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeoutCts.CancelAfter(timeout);
        using var client = new TcpClient();
        await client.ConnectAsync(IPAddress.Loopback, 9000, timeoutCts.Token).ConfigureAwait(false);
        using var stream = client.GetStream();
        var request = FastCgiHealthRequest.Build(installRoot);
        await stream.WriteAsync(request, timeoutCts.Token).ConfigureAwait(false);
        await stream.FlushAsync(timeoutCts.Token).ConfigureAwait(false);

        using var records = new MemoryStream();
        var header = new byte[8];
        var sawEnd = false;
        while (!sawEnd)
        {
            await ReadExactlyAsync(stream, header, timeoutCts.Token).ConfigureAwait(false);
            if (header[0] != 1)
            {
                throw new HealthProbeException("unexpected FastCGI version");
            }

            var type = header[1];
            var contentLength = (header[4] << 8) | header[5];
            var paddingLength = header[6];
            records.Write(header);
            var body = new byte[contentLength + paddingLength];
            await ReadExactlyAsync(stream, body, timeoutCts.Token).ConfigureAwait(false);
            records.Write(body);
            if (type == 3)
            {
                sawEnd = true;
            }

            if (records.Length > FastCgiResponseParser.MaxResponseBytes)
            {
                throw new HealthProbeException("FastCGI response exceeds 64 KiB");
            }
        }

        var response = FastCgiResponseParser.Parse(records.ToArray());
        if (response.HttpStatus != 200
            || !response.JsonSuccess
            || !string.Equals(response.JsonMessage, "pong", StringComparison.Ordinal)
            || response.AppStatus != 0
            || response.ProtocolStatus != 0)
        {
            throw new HealthProbeException(
                $"PHP health response is not ready (status={response.HttpStatus}, app={response.AppStatus}, protocol={response.ProtocolStatus})");
        }

        return response;
    }

    private static async Task ReadExactlyAsync(NetworkStream stream, Memory<byte> buffer, CancellationToken cancellationToken)
    {
        var offset = 0;
        while (offset < buffer.Length)
        {
            var read = await stream.ReadAsync(buffer[offset..], cancellationToken).ConfigureAwait(false);
            if (read == 0)
            {
                throw new HealthProbeException("FastCGI connection closed before complete response");
            }

            offset += read;
        }
    }
}
