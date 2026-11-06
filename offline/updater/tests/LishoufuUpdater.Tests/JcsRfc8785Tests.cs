using System.Text;
using System.Text.Json;
using Lishoufu.Updater.Core.Json;
using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class JcsRfc8785Tests
{
    [Theory]
    [InlineData("0000000000000000", "0")]
    [InlineData("8000000000000000", "0")]
    [InlineData("0000000000000001", "5e-324")]
    [InlineData("8000000000000001", "-5e-324")]
    [InlineData("7fefffffffffffff", "1.7976931348623157e+308")]
    [InlineData("ffefffffffffffff", "-1.7976931348623157e+308")]
    [InlineData("4340000000000000", "9007199254740992")]
    [InlineData("c340000000000000", "-9007199254740992")]
    [InlineData("4430000000000000", "295147905179352830000")]
    [InlineData("44b52d02c7e14af5", "9.999999999999997e+22")]
    [InlineData("44b52d02c7e14af6", "1e+23")]
    [InlineData("44b52d02c7e14af7", "1.0000000000000001e+23")]
    [InlineData("444b1ae4d6e2ef4e", "999999999999999700000")]
    [InlineData("444b1ae4d6e2ef4f", "999999999999999900000")]
    [InlineData("444b1ae4d6e2ef50", "1e+21")]
    [InlineData("3eb0c6f7a0b5ed8c", "9.999999999999997e-7")]
    [InlineData("3eb0c6f7a0b5ed8d", "0.000001")]
    [InlineData("41b3de4355555553", "333333333.3333332")]
    [InlineData("41b3de4355555554", "333333333.33333325")]
    [InlineData("41b3de4355555555", "333333333.3333333")]
    [InlineData("41b3de4355555556", "333333333.3333334")]
    [InlineData("41b3de4355555557", "333333333.33333343")]
    [InlineData("becbf647612f3696", "-0.0000033333333333333333")]
    [InlineData("43143ff3c1cb0959", "1424953923781206.2")]
    public void AppendixBNumberSerialization(string bitsHex, string expected)
    {
        var bits = unchecked((long)Convert.ToUInt64(bitsHex, 16));
        var value = BitConverter.Int64BitsToDouble(bits);
        Assert.Equal(expected, JcsCanonicalizer.FormatNumber(value));
    }

    [Fact]
    public void AppendixBSampleCanonicalization()
    {
        var sampleString =
            new string(new[] { (char)0x20ac, '$', (char)0x0f, (char)0x0a }) +
            "A'B" +
            new string(new[] { (char)0x22, (char)0x5c, (char)0x5c, (char)0x22, (char)0x2f });
        var input =
            "{\"numbers\":[333333333.33333329,1E30,4.50,2e-3,0.000000000000000000000000001],\"string\":" +
            JsonSerializer.Serialize(sampleString) +
            ",\"literals\":[null,true,false]}";
        var expected =
            "{\"literals\":[null,true,false],\"numbers\":[333333333.3333333,1e+30,4.5,0.002,1e-27],\"string\":\"" +
            new string(new[] { (char)0x20ac, '$' }) +
            "\\u000f" + "\\n" + "A'B" + "\\\"" +
            new string(new[] { (char)0x5c, (char)0x5c, (char)0x5c, (char)0x5c }) +
            "\\\"" + "/" + "\"}";
        var actual = Encoding.UTF8.GetString(JcsCanonicalizer.Canonicalize(Encoding.UTF8.GetBytes(input)));
        Assert.Equal(expected, actual);
    }

    [Fact]
    public void RejectsNaNAndInfinity()
    {
        Assert.Throws<JcsException>(() => JcsCanonicalizer.FormatNumber(double.NaN));
        Assert.Throws<JcsException>(() => JcsCanonicalizer.FormatNumber(double.PositiveInfinity));
        Assert.Throws<JcsException>(() => JcsCanonicalizer.FormatNumber(double.NegativeInfinity));
    }
}
