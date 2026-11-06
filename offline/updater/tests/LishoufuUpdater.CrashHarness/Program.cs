using System.Text;
using Lishoufu.Updater.Core.Crypto;
using Lishoufu.Updater.Core.Files;
using Lishoufu.Updater.Core.Journal;
using Lishoufu.Updater.Core.Package;

namespace Lishoufu.Updater.CrashHarness;

/// <summary>
/// Test-only child process used to prove crash/kill behaviour. It is built
/// under tests/, is never published by build.ps1, and has no production role.
/// </summary>
internal static class Program
{
    private static int Main(string[] args)
    {
        try
        {
            if (args.Length == 0)
            {
                Console.Error.WriteLine("CRASH_HARNESS_FAIL missing mode");
                return 2;
            }

            var options = Parse(args.Skip(1).ToArray());
            return args[0] switch
            {
                "journal-kill" => JournalKill(options),
                "file-kill" => FileKill(options),
                _ => throw new ArgumentException("unknown mode: " + args[0]),
            };
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine("CRASH_HARNESS_FAIL " + ex);
            return 2;
        }
    }

    private static int JournalKill(IReadOnlyDictionary<string, string> options)
    {
        var dataRoot = Required(options, "data-root");
        var marker = Required(options, "marker");
        var store = new JournalStore(dataRoot);
        const string runId = "run-kill-journal";
        var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
        store.WriteInitial(
            top,
            new FileJournal { RunId = runId, PhaseSeq = 1 },
            new MigrationJournal { RunId = runId, PhaseSeq = 1 });

        top.Phase = "phase-2";
        top.PhaseSeq = 2;
        top.UpdatedAt = DateTimeOffset.Now.ToString("O");
        store.WriteTop(top);
        Signal(marker);
        for (var seq = 3; seq < 100_000; seq++)
        {
            top.Phase = "phase-" + seq;
            top.PhaseSeq = seq;
            top.UpdatedAt = DateTimeOffset.Now.ToString("O");
            store.WriteTop(top);
        }

        return 3;
    }

    private static int FileKill(IReadOnlyDictionary<string, string> options)
    {
        var package = Required(options, "package");
        var keyRingPath = Required(options, "key-ring");
        var installRoot = Required(options, "install-root");
        var dataRoot = Required(options, "data-root");
        var extractRoot = Required(options, "extract-root");
        var marker = Required(options, "marker");
        const string runId = "run-kill-file";

        using var verified = PackageVerifier.Verify(
            package,
            UpdateKeyRing.Load(keyRingPath),
            extractRoot,
            "1.0.0");
        var journals = new JournalStore(dataRoot);
        var top = new UpgradeJournal { RunId = runId, PhaseSeq = 1, Phase = "start" };
        journals.WriteInitial(
            top,
            new FileJournal { RunId = runId, PhaseSeq = 1 },
            new MigrationJournal { RunId = runId, PhaseSeq = 1 });

        var transaction = new FileTransaction(installRoot, dataRoot, runId, journals, seq =>
        {
            if (seq == 1)
            {
                Signal(marker);
                Thread.Sleep(Timeout.Infinite);
            }
        });
        transaction.Apply(verified, top);
        return 4;
    }

    private static void Signal(string path)
    {
        var directory = Path.GetDirectoryName(Path.GetFullPath(path));
        if (!string.IsNullOrEmpty(directory))
        {
            Directory.CreateDirectory(directory);
        }

        File.WriteAllText(path, "ready", new UTF8Encoding(false));
    }

    private static Dictionary<string, string> Parse(string[] args)
    {
        var result = new Dictionary<string, string>(StringComparer.Ordinal);
        for (var i = 0; i < args.Length; i++)
        {
            if (!args[i].StartsWith("--", StringComparison.Ordinal) || i + 1 >= args.Length)
            {
                throw new ArgumentException("expected --name value pairs");
            }

            result[args[i][2..]] = args[++i];
        }

        return result;
    }

    private static string Required(IReadOnlyDictionary<string, string> options, string name)
        => options.TryGetValue(name, out var value) && !string.IsNullOrWhiteSpace(value)
            ? value
            : throw new ArgumentException("missing --" + name);
}
