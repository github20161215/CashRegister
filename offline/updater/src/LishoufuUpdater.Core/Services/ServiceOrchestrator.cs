using System.Diagnostics;

namespace Lishoufu.Updater.Core.Services;

public sealed record ServiceStopResult(
    IReadOnlyList<string> OriginallyRunning,
    IReadOnlyList<ServiceSnapshot> StoppedOrMissing);

public sealed class ServiceOrchestrator
{
    private readonly IServiceController _controller;
    private readonly TimeSpan _interval;
    private readonly TimeSpan _timeout;

    public ServiceOrchestrator(
        IServiceController controller,
        TimeSpan? interval = null,
        TimeSpan? timeout = null)
    {
        _controller = controller;
        _interval = interval ?? TimeSpan.FromSeconds(2);
        _timeout = timeout ?? TimeSpan.FromSeconds(120);
    }

    public ServiceStopResult StopBusinessServices(CancellationToken cancellationToken = default)
    {
        var originallyRunning = new List<string>();
        var stopped = new List<ServiceSnapshot>();
        foreach (var name in ServiceNames.UpgradeStopOrder)
        {
            cancellationToken.ThrowIfCancellationRequested();
            var state = _controller.GetState(name);
            switch (state)
            {
                case LishoufuServiceState.Missing:
                    stopped.Add(new ServiceSnapshot(name, state));
                    break;
                case LishoufuServiceState.Stopped:
                    stopped.Add(new ServiceSnapshot(name, state));
                    break;
                case LishoufuServiceState.Running:
                    originallyRunning.Add(name);
                    _controller.Stop(name);
                    WaitForState(name, LishoufuServiceState.Stopped, cancellationToken);
                    stopped.Add(new ServiceSnapshot(name, LishoufuServiceState.Stopped));
                    break;
                case LishoufuServiceState.StopPending:
                    WaitForState(name, LishoufuServiceState.Stopped, cancellationToken);
                    stopped.Add(new ServiceSnapshot(name, LishoufuServiceState.Stopped));
                    break;
                default:
                    throw new ServiceControlException(
                        $"service {name} is in unexpected state {state}; refusing to continue");
            }
        }

        foreach (var name in ServiceNames.BusinessStartOrder)
        {
            var state = _controller.GetState(name);
            if (state is not (LishoufuServiceState.Stopped or LishoufuServiceState.Missing))
            {
                throw new ServiceControlException(
                    $"service {name} is not exactly Stopped/Missing after stop: {state}");
            }
        }

        return new ServiceStopResult(originallyRunning, stopped);
    }

    public void StartBusinessServices(
        IReadOnlyCollection<string> originallyRunning,
        Func<string, CancellationToken, Task> readinessCheck,
        CancellationToken cancellationToken = default)
    {
        var toStart = ServiceNames.BusinessStartOrder
            .Where(name => originallyRunning.Contains(name, StringComparer.Ordinal))
            .ToList();
        var started = new List<string>();
        try
        {
            foreach (var name in toStart)
            {
                cancellationToken.ThrowIfCancellationRequested();
                var state = _controller.GetState(name);
                if (state == LishoufuServiceState.Missing)
                {
                    continue;
                }

                if (state is not (LishoufuServiceState.Stopped or LishoufuServiceState.Running))
                {
                    throw new ServiceControlException(
                        $"service {name} is in unexpected state {state}; refusing to start");
                }

                if (state == LishoufuServiceState.Stopped)
                {
                    _controller.Start(name);
                    WaitForState(name, LishoufuServiceState.Running, cancellationToken);
                }

                started.Add(name);
                try
                {
                    readinessCheck(name, cancellationToken).GetAwaiter().GetResult();
                }
                catch (Exception ex)
                {
                    throw new ServiceStartException($"service readiness failed: {name}: {ex.Message}", ex);
                }
            }
        }
        catch
        {
            StopStartedServices(started, cancellationToken);
            throw;
        }
    }

    private void StopStartedServices(IReadOnlyList<string> started, CancellationToken cancellationToken)
    {
        foreach (var name in started.Reverse())
        {
            try
            {
                var state = _controller.GetState(name);
                if (state == LishoufuServiceState.Running)
                {
                    _controller.Stop(name);
                    WaitForState(name, LishoufuServiceState.Stopped, cancellationToken);
                }
            }
            catch
            {
                // Preserve the original failure; the journal retains the service state.
            }
        }
    }

    private void WaitForState(string name, LishoufuServiceState expected, CancellationToken cancellationToken)
    {
        var stopwatch = Stopwatch.StartNew();
        while (stopwatch.Elapsed < _timeout)
        {
            cancellationToken.ThrowIfCancellationRequested();
            var state = _controller.GetState(name);
            if (state == expected)
            {
                return;
            }

            if (state is LishoufuServiceState.Missing && expected == LishoufuServiceState.Stopped)
            {
                return;
            }

            Thread.Sleep(_interval);
        }

        throw new ServiceControlException(
            $"timed out waiting for service {name} to become {expected}; last={_controller.GetState(name)}");
    }
}

public sealed class ServiceStartException : Exception
{
    public ServiceStartException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
