using System.Text.RegularExpressions;

namespace Lishoufu.Updater.Core.Config;

public sealed partial class OfflineEnv
{
    private readonly Dictionary<string, string> _values;

    private OfflineEnv(Dictionary<string, string> values)
    {
        _values = values;
    }

    public static OfflineEnv Load(string path)
    {
        if (!File.Exists(path))
        {
            throw new OfflineEnvException($"offline.env is missing: {path}");
        }

        return Parse(File.ReadAllText(path));
    }

    public static OfflineEnv Parse(string text)
    {
        var values = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach (var rawLine in text.Split('\n'))
        {
            var line = rawLine.TrimEnd('\r');
            if (line.Length == 0 || line.TrimStart().StartsWith(";", StringComparison.Ordinal)
                || line.TrimStart().StartsWith("#", StringComparison.Ordinal))
            {
                continue;
            }

            var match = LinePattern().Match(line);
            if (!match.Success)
            {
                throw new OfflineEnvException($"invalid offline.env line: {line}");
            }

            var name = match.Groups[1].Value;
            var value = Unescape(match.Groups[2].Value);
            if (!values.TryAdd(name, value))
            {
                throw new OfflineEnvException($"duplicate offline.env key: {name}");
            }
        }

        foreach (var required in new[] { "DB_DSN", "DB_USER", "DB_PASS" })
        {
            if (!values.ContainsKey(required))
            {
                throw new OfflineEnvException($"offline.env is missing {required}");
            }
        }

        var env = new OfflineEnv(values);
        _ = env.Database;
        return env;
    }

    public string? Get(string name) => _values.TryGetValue(name, out var value) ? value : null;

    public DatabaseConnection Database
    {
        get
        {
            var dsn = Get("DB_DSN") ?? throw new OfflineEnvException("DB_DSN is missing");
            if (!dsn.StartsWith("mysql:", StringComparison.OrdinalIgnoreCase))
            {
                throw new OfflineEnvException("DB_DSN must start with mysql:");
            }

            var parts = dsn["mysql:".Length..].Split(';', StringSplitOptions.RemoveEmptyEntries);
            var dict = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            foreach (var part in parts)
            {
                var index = part.IndexOf('=');
                if (index <= 0)
                {
                    continue;
                }

                dict[part[..index].Trim()] = part[(index + 1)..].Trim();
            }

            var host = dict.TryGetValue("host", out var h) ? h : "127.0.0.1";
            var port = dict.TryGetValue("port", out var p) && int.TryParse(p, out var parsed) ? parsed : 3306;
            var database = dict.TryGetValue("dbname", out var d) ? d : string.Empty;
            if (!string.Equals(host, "127.0.0.1", StringComparison.Ordinal)
                && !string.Equals(host, "localhost", StringComparison.OrdinalIgnoreCase))
            {
                throw new OfflineEnvException($"DB_DSN host must be loopback: {host}");
            }

            if (port is < 1 or > 65535 || database.Length == 0)
            {
                throw new OfflineEnvException("DB_DSN port/dbname is invalid");
            }

            return new DatabaseConnection(
                "127.0.0.1",
                port,
                database,
                Get("DB_USER") ?? throw new OfflineEnvException("DB_USER is missing"),
                Get("DB_PASS") ?? throw new OfflineEnvException("DB_PASS is missing"));
        }
    }

    [GeneratedRegex("^([A-Za-z_][A-Za-z0-9_]*)=\"(.*)\"$", RegexOptions.CultureInvariant)]
    private static partial Regex LinePattern();

    private static string Unescape(string value)
    {
        var builder = new System.Text.StringBuilder(value.Length);
        for (var i = 0; i < value.Length; i++)
        {
            if (value[i] == '\\' && i + 1 < value.Length && value[i + 1] is '\\' or '"')
            {
                builder.Append(value[++i]);
            }
            else
            {
                builder.Append(value[i]);
            }
        }

        return builder.ToString();
    }
}

public sealed record DatabaseConnection(
    string Host,
    int Port,
    string Database,
    string User,
    string Password);

public sealed class OfflineEnvException : Exception
{
    public OfflineEnvException(string message)
        : base(message)
    {
    }

    public OfflineEnvException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
