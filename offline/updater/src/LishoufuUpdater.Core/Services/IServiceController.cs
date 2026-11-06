namespace Lishoufu.Updater.Core.Services;

public interface IServiceController
{
    LishoufuServiceState GetState(string serviceName);

    void Start(string serviceName);

    void Stop(string serviceName);
}

public sealed class ServiceControlException : Exception
{
    public ServiceControlException(string message)
        : base(message)
    {
    }

    public ServiceControlException(string message, Exception innerException)
        : base(message, innerException)
    {
    }
}
