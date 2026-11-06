using System.Net;
using System.Text.Json;

namespace Lishoufu.Updater.Core.Health;

public static class HttpHealthProbe
{
    public const int MaxResponseBytes = 64 * 1024;

    public static async Task<HealthProbeResult> ProbeAsync(
        Uri uri,
        bool requirePong,
        TimeSpan timeout,
        CancellationToken cancellationToken = default)
    {
        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeoutCts.CancelAfter(timeout);
        using var handler = new SocketsHttpHandler
        {
            UseProxy = false,
            AllowAutoRedirect = false,
            ConnectTimeout = timeout,
        };
        using var client = new HttpClient(handler)
        {
            MaxResponseContentBufferSize = MaxResponseBytes,
            Timeout = Timeout.InfiniteTimeSpan,
        };
        using var request = new HttpRequestMessage(HttpMethod.Get, uri);
        using var response = await client.SendAsync(
            request,
            HttpCompletionOption.ResponseHeadersRead,
            timeoutCts.Token).ConfigureAwait(false);
        var bytes = await response.Content.ReadAsByteArrayAsync(timeoutCts.Token).ConfigureAwait(false);
        if (bytes.Length > MaxResponseBytes)
        {
            throw new HealthProbeException("HTTP health response exceeds 64 KiB");
        }

        if (response.StatusCode != HttpStatusCode.OK)
        {
            throw new HealthProbeException($"HTTP health returned {(int)response.StatusCode}");
        }

        using var json = JsonDocument.Parse(bytes);
        var root = json.RootElement;
        var success = root.TryGetProperty("success", out var successElement)
            && successElement.ValueKind == JsonValueKind.True;
        var message = root.TryGetProperty("message", out var messageElement)
            ? messageElement.GetString() ?? string.Empty
            : string.Empty;
        if (!success || (requirePong && !string.Equals(message, "pong", StringComparison.Ordinal)))
        {
            throw new HealthProbeException("HTTP health JSON is not ready");
        }

        return new HealthProbeResult(true, message);
    }
}

public sealed record HealthProbeResult(bool Success, string Message);
