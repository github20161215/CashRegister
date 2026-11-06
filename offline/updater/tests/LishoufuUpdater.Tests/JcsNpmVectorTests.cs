using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Json;
using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class JcsNpmVectorTests
{
    [Fact]
    public void MatchesCanonicalize510ByteForByte()
    {
        var path = Path.Combine(AppContext.BaseDirectory, "testdata", "jcs-vectors.json");
        using var document = JsonDocument.Parse(File.ReadAllBytes(path));
        var vectors = document.RootElement;
        Assert.True(vectors.GetArrayLength() > 0);
        foreach (var vector in vectors.EnumerateArray())
        {
            var name = vector.GetProperty("name").GetString();
            var input = vector.GetProperty("input").GetString() ?? throw new InvalidOperationException("missing input");
            var expected = vector.GetProperty("expected").GetString() ?? throw new InvalidOperationException("missing expected");
            var actual = Encoding.UTF8.GetString(JcsCanonicalizer.Canonicalize(Encoding.UTF8.GetBytes(input)));
            Assert.True(string.Equals(expected, actual, StringComparison.Ordinal), name + " expected=" + expected + " actual=" + actual);
        }
    }
}
