using Xunit;

namespace Lishoufu.Updater.Tests;

public sealed class LegacyHarnessTests
{
    [Fact]
    public void ExistingHarnessSuitePasses()
    {
        var failures = Program.RunAll();
        Assert.True(failures.Count == 0, string.Join(Environment.NewLine, failures));
    }
}
