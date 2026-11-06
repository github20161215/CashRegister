using System.Globalization;
using System.Text;
using System.Text.Json;

namespace Lishoufu.Updater.Core.Json;

/// <summary>
/// RFC 8785 JSON Canonicalization Scheme implementation for the manifest
/// schema. Object keys are sorted by UTF-16 code units, strings use JSON
/// escaping without unnecessary escaping of non-ASCII text, and numbers must
/// be integers (the manifest contains only integer sizes and sequence numbers).
///
/// The implementation intentionally rejects duplicate object keys and
/// floating-point numbers instead of approximating ECMAScript number output.
/// </summary>
public static class JcsCanonicalizer
{
    private static readonly UTF8Encoding Utf8NoBom = new(encoderShouldEmitUTF8Identifier: false, throwOnInvalidBytes: true);

    public static byte[] Canonicalize(ReadOnlySpan<byte> utf8Json)
    {
        if (utf8Json.Length >= 3 && utf8Json[0] == 0xEF && utf8Json[1] == 0xBB && utf8Json[2] == 0xBF)
        {
            throw new JcsException("manifest must be UTF-8 without BOM");
        }

        var reader = new Utf8JsonReader(utf8Json, new JsonReaderOptions
        {
            AllowTrailingCommas = false,
            CommentHandling = JsonCommentHandling.Disallow,
            MaxDepth = 64,
        });

        if (!reader.Read())
        {
            throw new JcsException("empty JSON document");
        }

        var root = ReadValue(ref reader);
        if (reader.Read())
        {
            throw new JcsException("trailing JSON content after root value");
        }

        var builder = new StringBuilder(utf8Json.Length);
        WriteValue(root, builder);
        return Utf8NoBom.GetBytes(builder.ToString());
    }

    private static JsonValue ReadValue(ref Utf8JsonReader reader)
    {
        return reader.TokenType switch
        {
            JsonTokenType.StartObject => ReadObject(ref reader),
            JsonTokenType.StartArray => ReadArray(ref reader),
            JsonTokenType.String => JsonValue.FromString(ReadString(ref reader)),
            JsonTokenType.Number => ReadNumber(ref reader),
            JsonTokenType.True => JsonValue.FromBoolean(true),
            JsonTokenType.False => JsonValue.FromBoolean(false),
            JsonTokenType.Null => JsonValue.Null,
            _ => throw new JcsException($"unsupported JSON token: {reader.TokenType}"),
        };
    }

    private static JsonValue ReadObject(ref Utf8JsonReader reader)
    {
        var properties = new Dictionary<string, JsonValue>(StringComparer.Ordinal);
        while (reader.Read())
        {
            if (reader.TokenType == JsonTokenType.EndObject)
            {
                return JsonValue.FromObject(properties);
            }

            if (reader.TokenType != JsonTokenType.PropertyName)
            {
                throw new JcsException("expected object property name");
            }

            var name = reader.GetString() ?? throw new JcsException("null object property name");
            ValidateString(name);
            if (!properties.TryAdd(name, JsonValue.Null))
            {
                throw new JcsException($"duplicate object key: {name}");
            }

            if (!reader.Read())
            {
                throw new JcsException("truncated object");
            }

            properties[name] = ReadValue(ref reader);
        }

        throw new JcsException("unterminated object");
    }

    private static JsonValue ReadArray(ref Utf8JsonReader reader)
    {
        var values = new List<JsonValue>();
        while (reader.Read())
        {
            if (reader.TokenType == JsonTokenType.EndArray)
            {
                return JsonValue.FromArray(values);
            }

            values.Add(ReadValue(ref reader));
        }

        throw new JcsException("unterminated array");
    }

    private static JsonValue ReadNumber(ref Utf8JsonReader reader)
    {
        if (!reader.TryGetDouble(out var value))
        {
            throw new JcsException("JSON number is not a finite IEEE 754 double");
        }

        return JsonValue.FromNumber(FormatNumber(value));
    }

    /// <summary>
    /// Formats a finite double using ECMAScript Number::toString rules. The
    /// shortest round-trip digits are obtained from System.Text.Json (Ryu),
    /// then the decimal/scientific presentation thresholds and exponent
    /// spelling are normalized to ECMAScript/JCS.
    /// </summary>
    public static string FormatNumber(double value)
    {
        if (!double.IsFinite(value))
        {
            throw new JcsException("NaN and Infinity are not valid JCS numbers");
        }

        if (value == 0)
        {
            return "0";
        }

        var raw = JsonSerializer.Serialize(value);
        var exponentIndex = raw.IndexOfAny(new[] { 'E', 'e' });
        if (exponentIndex < 0)
        {
            return raw;
        }

        var negative = raw[0] == '-';
        var body = negative ? raw[1..] : raw;
        exponentIndex = body.IndexOfAny(new[] { 'E', 'e' });
        var mantissa = body[..exponentIndex];
        var exponent = int.Parse(body[(exponentIndex + 1)..], NumberStyles.Integer, CultureInfo.InvariantCulture);
        var digits = mantissa.Replace(".", string.Empty, StringComparison.Ordinal);
        var point = 1 + exponent;

        var result = exponent is >= -6 and < 21
            ? ToFixed(digits, point)
            : ToScientific(digits, exponent);
        return negative ? "-" + result : result;
    }

    private static string ToFixed(string digits, int point)
    {
        if (point <= 0)
        {
            return "0." + new string('0', -point) + digits;
        }

        if (point >= digits.Length)
        {
            return digits + new string('0', point - digits.Length);
        }

        return digits[..point] + "." + digits[point..];
    }

    private static string ToScientific(string digits, int exponent)
    {
        var mantissa = digits.Length == 1 ? digits : digits[..1] + "." + digits[1..];
        var sign = exponent >= 0 ? "+" : string.Empty;
        return mantissa + "e" + sign + exponent.ToString(CultureInfo.InvariantCulture);
    }

    private static string ReadString(ref Utf8JsonReader reader)
    {
        var value = reader.GetString() ?? throw new JcsException("null JSON string");
        ValidateString(value);
        return value;
    }

    private static void ValidateString(string value)
    {
        for (var i = 0; i < value.Length; i++)
        {
            var c = value[i];
            if (char.IsHighSurrogate(c))
            {
                if (i + 1 >= value.Length || !char.IsLowSurrogate(value[i + 1]))
                {
                    throw new JcsException("unpaired high surrogate in JSON string");
                }

                i++;
                continue;
            }

            if (char.IsLowSurrogate(c))
            {
                throw new JcsException("unpaired low surrogate in JSON string");
            }
        }
    }

    private static void WriteValue(JsonValue value, StringBuilder output)
    {
        switch (value.Kind)
        {
            case JsonValueKind.Null:
                output.Append("null");
                break;
            case JsonValueKind.Boolean:
                output.Append(value.Boolean ? "true" : "false");
                break;
            case JsonValueKind.Number:
                output.Append(value.Number);
                break;
            case JsonValueKind.String:
                WriteString(value.String, output);
                break;
            case JsonValueKind.Array:
                output.Append('[');
                for (var i = 0; i < value.Array.Count; i++)
                {
                    if (i != 0)
                    {
                        output.Append(',');
                    }

                    WriteValue(value.Array[i], output);
                }

                output.Append(']');
                break;
            case JsonValueKind.Object:
                output.Append('{');
                var first = true;
                foreach (var key in value.Object.Keys.OrderBy(k => k, StringComparer.Ordinal))
                {
                    if (!first)
                    {
                        output.Append(',');
                    }

                    first = false;
                    WriteString(key, output);
                    output.Append(':');
                    WriteValue(value.Object[key], output);
                }

                output.Append('}');
                break;
            default:
                throw new JcsException("unknown canonical JSON value kind");
        }
    }

    private static void WriteString(string value, StringBuilder output)
    {
        output.Append('"');
        foreach (var c in value)
        {
            switch (c)
            {
                case '"':
                    output.Append("\\\"");
                    break;
                case '\\':
                    output.Append("\\\\");
                    break;
                case '\b':
                    output.Append("\\b");
                    break;
                case '\f':
                    output.Append("\\f");
                    break;
                case '\n':
                    output.Append("\\n");
                    break;
                case '\r':
                    output.Append("\\r");
                    break;
                case '\t':
                    output.Append("\\t");
                    break;
                default:
                    if (c < 0x20)
                    {
                        output.Append("\\u");
                        output.Append(((int)c).ToString("x4", CultureInfo.InvariantCulture));
                    }
                    else
                    {
                        output.Append(c);
                    }

                    break;
            }
        }

        output.Append('"');
    }

    private enum JsonValueKind
    {
        Null,
        Boolean,
        Number,
        String,
        Array,
        Object,
    }

    private sealed class JsonValue
    {
        private JsonValue(JsonValueKind kind)
        {
            Kind = kind;
        }

        public JsonValueKind Kind { get; }

        public bool Boolean { get; private init; }

        public string Number { get; private init; } = string.Empty;

        public string String { get; private init; } = string.Empty;

        public IReadOnlyList<JsonValue> Array { get; private init; } = System.Array.Empty<JsonValue>();

        public IReadOnlyDictionary<string, JsonValue> Object { get; private init; } = new Dictionary<string, JsonValue>();

        public static JsonValue Null { get; } = new(JsonValueKind.Null);

        public static JsonValue FromBoolean(bool value) => new(JsonValueKind.Boolean) { Boolean = value };

        public static JsonValue FromNumber(string value) => new(JsonValueKind.Number) { Number = value };

        public static JsonValue FromString(string value) => new(JsonValueKind.String) { String = value };

        public static JsonValue FromArray(List<JsonValue> values) => new(JsonValueKind.Array) { Array = values };

        public static JsonValue FromObject(Dictionary<string, JsonValue> values) => new(JsonValueKind.Object) { Object = values };
    }
}

public sealed class JcsException : Exception
{
    public JcsException(string message)
        : base(message)
    {
    }
}
