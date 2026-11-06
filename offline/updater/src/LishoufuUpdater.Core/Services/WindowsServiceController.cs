using System.ComponentModel;
using System.Runtime.Versioning;
using System.ServiceProcess;

namespace Lishoufu.Updater.Core.Services;

[SupportedOSPlatform("windows")]
public sealed class WindowsServiceController : IServiceController
{
    public LishoufuServiceState GetState(string serviceName)
    {
        try
        {
            using var service = new ServiceController(serviceName);
            return service.Status switch
            {
                ServiceControllerStatus.Stopped => LishoufuServiceState.Stopped,
                ServiceControllerStatus.StartPending => LishoufuServiceState.StartPending,
                ServiceControllerStatus.StopPending => LishoufuServiceState.StopPending,
                ServiceControllerStatus.Running => LishoufuServiceState.Running,
                ServiceControllerStatus.Paused => LishoufuServiceState.Paused,
                _ => LishoufuServiceState.Unknown,
            };
        }
        catch (InvalidOperationException)
        {
            return LishoufuServiceState.Missing;
        }
        catch (Win32Exception)
        {
            return LishoufuServiceState.Missing;
        }
    }

    public void Start(string serviceName)
    {
        try
        {
            using var service = new ServiceController(serviceName);
            service.Start();
        }
        catch (Exception ex) when (ex is InvalidOperationException or Win32Exception or UnauthorizedAccessException)
        {
            throw new ServiceControlException($"cannot start service {serviceName}: {ex.Message}", ex);
        }
    }

    public void Stop(string serviceName)
    {
        try
        {
            using var service = new ServiceController(serviceName);
            service.Stop();
        }
        catch (InvalidOperationException ex)
        {
            throw new ServiceControlException($"cannot stop service {serviceName}: {ex.Message}", ex);
        }
        catch (Win32Exception ex)
        {
            throw new ServiceControlException($"cannot stop service {serviceName}: {ex.Message}", ex);
        }
    }
}
