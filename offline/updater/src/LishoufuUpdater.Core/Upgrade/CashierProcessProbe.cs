using System.Diagnostics;

namespace Lishoufu.Updater.Core.Upgrade;

public interface ICashierProcessProbe
{
    IReadOnlyList<string> GetRunningCashRegisterProcesses();
}

public sealed class WindowsCashierProcessProbe : ICashierProcessProbe
{
    public IReadOnlyList<string> GetRunningCashRegisterProcesses()
    {
        var names = new List<string>();
        foreach (var process in Process.GetProcessesByName("CashRegister"))
        {
            using (process)
            {
                names.Add(process.ProcessName);
            }
        }

        return names;
    }
}
