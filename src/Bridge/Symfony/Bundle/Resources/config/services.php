<?php

declare(strict_types=1);

use ProxyManager\Configuration;
use ProxyManager\FileLocator\FileLocator;
use ProxyManager\GeneratorStrategy\FileWriterGeneratorStrategy;
use ProxyManager\Signature\SignatureGenerator;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\ConnectionDisposer;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\ConnectionStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\ORM\EntityManagerStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\Metrics\MetricsProvider as OpenSwooleMetricsProvider;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Metrics\MetricsProvider as SwooleMetricsProvider;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\EventDispatcher\EventDispatchingServerStartHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\EventDispatcher\EventDispatchingWorkerErrorHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\EventDispatcher\EventDispatchingWorkerExitHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\EventDispatcher\EventDispatchingWorkerStartHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\EventDispatcher\EventDispatchingWorkerStopHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\FileLocatorFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Instantiator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ProxyDirectoryHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ReadonlyAwareAccessInterceptorValueHolderFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Signature\ReadonlyAwareClassSignatureGenerator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Signature\ReadonlyAwareSignatureChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\UnmanagedFactoryInstantiator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerExitedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\EventDispatcherStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\HttpKernelTraceableEventDispatcherStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\TraceableEventDispatcherStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\DefaultRequestFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\DefaultResponseProcessorInjector;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\EndResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\NoOpStreamedResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\RequestFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseHeadersAndStatusProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessorInjector;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\Session\SwooleSessionStorage;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\Session\SwooleSessionStorageFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SetRequestRuntimeConfiguration;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\StreamedResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\ContextReleasingHttpKernelRequestHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\HttpKernelRequestHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\KernelCloner;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ExceptionLoggingTransportHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ServiceResettingTransportHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Router\LockingConfigCacheFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Router\LockingLoader;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RunningCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\StopCheck;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\WorkerStopSignal;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Common\System\Extension;
use SwooleBundle\SwooleBundle\Common\System\System;
use SwooleBundle\SwooleBundle\Component\AtomicCounter;
use SwooleBundle\SwooleBundle\Component\Concurrency\ConsumerRetention;
use SwooleBundle\SwooleBundle\Component\ExceptionArrayTransformer;
use SwooleBundle\SwooleBundle\Component\GeneratedCollection;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutex;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutexFactory;
use SwooleBundle\SwooleBundle\Component\Locking\FirstTimeOnly\FirstTimeOnlyMutexFactory;
use SwooleBundle\SwooleBundle\Component\Locking\RecursiveOwner\RecursiveOwnerMutexFactory;
use SwooleBundle\SwooleBundle\Metrics\Formatter\JsonMetricsFormatter;
use SwooleBundle\SwooleBundle\Metrics\Formatter\MetricsFormatterResolver;
use SwooleBundle\SwooleBundle\Metrics\Formatter\OpenMetricsFormatter;
use SwooleBundle\SwooleBundle\Metrics\MetricsProvider;
use SwooleBundle\SwooleBundle\Metrics\SystemMetricsProviderRegistry;
use SwooleBundle\SwooleBundle\Server\Api\Api;
use SwooleBundle\SwooleBundle\Server\Api\ApiServer;
use SwooleBundle\SwooleBundle\Server\Api\ApiServerClient;
use SwooleBundle\SwooleBundle\Server\Api\ApiServerClientFactory;
use SwooleBundle\SwooleBundle\Server\Api\ApiServerRequestHandler;
use SwooleBundle\SwooleBundle\Server\Api\WithApiServerConfiguration;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\Configurator\CallableChainConfiguratorFactory;
use SwooleBundle\SwooleBundle\Server\Configurator\WithHttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\Configurator\WithPipeMessageHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithRequestHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithServerManagerStartHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithServerManagerStopHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithServerShutdownHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithServerStartHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithSwooleTableStorageConfigurator;
use SwooleBundle\SwooleBundle\Server\Configurator\WithTaskFinishedHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithTaskHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithWorkerErrorHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithWorkerExitHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithWorkerStartHandler;
use SwooleBundle\SwooleBundle\Server\Configurator\WithWorkerStopHandler;
use SwooleBundle\SwooleBundle\Server\DefaultHttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServerFactory;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\NoOpServerManagerStartHandler;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\NoOpServerManagerStopHandler;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\NoOpServerShutdownHandler;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\ServerManagerStartHandler;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\ServerManagerStopHandler;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\ServerShutdownHandler;
use SwooleBundle\SwooleBundle\Server\LifecycleHandler\ServerStartHandler;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareInjector;
use SwooleBundle\SwooleBundle\Server\PipeMessageHandler\NoOpPipeMessageHandler;
use SwooleBundle\SwooleBundle\Server\PipeMessageHandler\PipeMessageHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\ExceptionHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\JsonExceptionHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\ProductionExceptionHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionRequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\LimitedRequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use SwooleBundle\SwooleBundle\Server\Runtime\CallableBootManager;
use SwooleBundle\SwooleBundle\Server\Runtime\CallableBootManagerFactory;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\ContainerFreshness;
use SwooleBundle\SwooleBundle\Server\Session\Storage;
use SwooleBundle\SwooleBundle\Server\Session\SwooleTableStorage;
use SwooleBundle\SwooleBundle\Server\TaskHandler\NoOpTaskFinishedHandler;
use SwooleBundle\SwooleBundle\Server\TaskHandler\NoOpTaskHandler;
use SwooleBundle\SwooleBundle\Server\TaskHandler\TaskFinishedHandler;
use SwooleBundle\SwooleBundle\Server\TaskHandler\TaskHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerErrorHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerExitHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStartHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStopHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $parameters = $containerConfigurator->parameters();

    $parameters->set('swoole_bundle.coroutines_support.enabled', false);

    $parameters->set('swoole_bundle.coroutines_support.compile_processors', []);

    $parameters->set('swoole_bundle.coroutines_support.stability_checkers', []);

    $parameters->set('swoole_bundle.coroutines_support.max_service_instances', 100000);

    $parameters->set('swoole_bundle.coroutines_support.max_idle_service_instances', null);

    $parameters->set('swoole_bundle.cache_dir_name', 'swoole_bundle');

    $parameters->set('swoole_bundle.cache_dir', '%kernel.cache_dir%/%swoole_bundle.cache_dir_name%');

    $parameters->set('swoole_bundle.service_proxy_cache_dir', '%swoole_bundle.cache_dir%/services');

    $services = $containerConfigurator->services();

    $services->defaults();

    $services->set(AtomicCounter::class)
        ->factory([
            AtomicCounter::class,
            'fromZero',
        ]);

    $services->set(System::class)
        ->factory([
            System::class,
            'create',
        ]);

    $services->set(ExceptionArrayTransformer::class);

    $services->set(MiddlewareInjector::class);

    $services->set(ExceptionHandler::class);

    $services->set(ProductionExceptionHandler::class);

    $services->set(JsonExceptionHandler::class)
        ->arg('$exceptionArrayTransformer', service(ExceptionArrayTransformer::class))
        ->arg('$verbosity', null);

    $services->set(ExceptionRequestHandler::class)
        ->arg('$decorated', service(HttpKernelRequestHandler::class))
        ->arg('$exceptionHandler', service(ExceptionHandler::class));

    $services->set(SetRequestRuntimeConfiguration::class)
        ->tag('swoole_bundle.bootable_service', [
            'priority' => -1000,
        ]);

    $services->alias(ResponseProcessorInjector::class, DefaultResponseProcessorInjector::class);

    $services->set(DefaultResponseProcessorInjector::class)
        ->arg('$responseProcessor', service('response_processor.headers_and_cookies.streamed'));

    $services->alias(RequestFactory::class, DefaultRequestFactory::class);

    $services->set(DefaultRequestFactory::class);

    $services->set(ResponseProcessor::class, EndResponseProcessor::class);

    $services->set(NoOpStreamedResponseProcessor::class)
        ->decorate(ResponseProcessor::class, priority: -100)
        ->args([
            service('SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\NoOpStreamedResponseProcessor.inner'),
        ]);

    $services->set('response_processor.headers_and_cookies.default', ResponseHeadersAndStatusProcessor::class)
        ->decorate(ResponseProcessor::class)
        ->args([
            service('response_processor.headers_and_cookies.default.inner'),
        ]);

    $services->set(StreamedResponseProcessor::class);

    $services->set('response_processor.headers_and_cookies.streamed', ResponseHeadersAndStatusProcessor::class)
        ->decorate(StreamedResponseProcessor::class)
        ->args([
            service('response_processor.headers_and_cookies.streamed.inner'),
        ]);

    $services->alias(RequestHandler::class, ExceptionRequestHandler::class);

    $services->set(HttpKernelRequestHandler::class)
        ->arg('$kernel', service('kernel'))
        ->arg('$requestFactory', service(RequestFactory::class))
        ->arg('$processorInjector', service(ResponseProcessorInjector::class))
        ->arg('$responseProcessor', service(ResponseProcessor::class))
        ->tag('swoole_bundle.bootable_service');

    $services->set(ContextReleasingHttpKernelRequestHandler::class)
        ->arg('$decorated', service(RequestHandler::class))
        ->arg('$coWrapper', service(CoWrapper::class));

    $services->set(SwooleSessionStorageFactory::class)
        ->arg('$storage', service(Storage::class))
        ->arg('$sessionOptions', '%session.storage.options%');

    $services->set(LimitedRequestHandler::class)
        ->arg('$decorated', service(RequestHandler::class))
        ->arg('$server', service(HttpServer::class))
        ->arg('$requestCounter', service(AtomicCounter::class))
        ->tag('swoole_bundle.bootable_service');

    $services->set(CallableBootManagerFactory::class);

    $services->set(SwooleTableStorage::class)
        ->factory([SwooleTableStorage::class, 'fromDefaults'])
        ->arg('$maxActiveSessions', '%swoole_bundle.session.max_active_sessions%')
        ->arg('$maxSessionDataBytes', '%swoole_bundle.session.max_data_bytes%');

    $services->set(WithSwooleTableStorageConfigurator::class)
        ->arg('$storage', service(SwooleTableStorage::class));

    $services->alias(Storage::class, SwooleTableStorage::class);

    $services->set(SwooleSessionStorage::class);

    $services->alias(Bootable::class, CallableBootManager::class);

    $services->set(CallableBootManager::class)
        ->factory([
            service(CallableBootManagerFactory::class),
            'make',
        ])
        ->args([
            tagged_iterator('swoole_bundle.bootable_service'),
        ]);

    $services->set(HttpServer::class)
        ->arg('$configuration', service(HttpServerConfiguration::class));

    $services->alias(WorkerStartHandler::class, EventDispatchingWorkerStartHandler::class);

    $services->alias(WorkerStopHandler::class, EventDispatchingWorkerStopHandler::class);

    $services->alias(WorkerErrorHandler::class, EventDispatchingWorkerErrorHandler::class);

    $services->alias(WorkerExitHandler::class, EventDispatchingWorkerExitHandler::class);

    $services->alias(ServerStartHandler::class, EventDispatchingServerStartHandler::class);

    $services->set(EventDispatchingWorkerStartHandler::class)
        ->arg('$eventDispatcher', service('event_dispatcher'));

    $services->set(EventDispatchingWorkerStopHandler::class)
        ->arg('$eventDispatcher', service('event_dispatcher'));

    $services->set(EventDispatchingWorkerExitHandler::class)
        ->arg('$eventDispatcher', service('event_dispatcher'));

    $services->set(EventDispatchingWorkerErrorHandler::class)
        ->arg('$eventDispatcher', service('event_dispatcher'));

    $services->set(EventDispatchingServerStartHandler::class)
        ->arg('$eventDispatcher', service('event_dispatcher'));

    $services->set(ServerShutdownHandler::class, NoOpServerShutdownHandler::class);

    $services->set(ServerManagerStartHandler::class, NoOpServerManagerStartHandler::class);

    $services->set(ServerManagerStopHandler::class, NoOpServerManagerStopHandler::class);

    $services->set(TaskHandler::class, NoOpTaskHandler::class);

    $services->set(TaskFinishedHandler::class, NoOpTaskFinishedHandler::class);

    $services->set(ExceptionLoggingTransportHandler::class)
        ->arg('$decorated', null)
        ->arg('$logger', service('logger'))
        ->tag('monolog.logger', [
            'channel' => 'swoole',
        ]);

    $services->set(PipeMessageHandler::class, NoOpPipeMessageHandler::class);

    $services->set(ServiceResettingTransportHandler::class)
        ->arg('$decorated', null)
        ->arg('$resetter', service('services_resetter'));

    $services->set(ApiServerClientFactory::class)
        ->arg('$sockets', service(Sockets::class));

    $services->set(ApiServerClient::class)
        ->factory([
            service(ApiServerClientFactory::class),
            'newClient',
        ]);

    $services->alias(Api::class, ApiServer::class);

    $services->set(ApiServer::class)
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class));

    $services->set(Sockets::class);

    $services->set(HttpServerConfiguration::class, DefaultHttpServerConfiguration::class);

    $services->set(WithHttpServerConfiguration::class)
        ->arg('$configuration', service(HttpServerConfiguration::class))
        ->arg('$swoole', service(Swoole::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithServerShutdownHandler::class)
        ->arg('$handler', service(ServerShutdownHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithServerManagerStartHandler::class)
        ->arg('$handler', service(ServerManagerStartHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithServerManagerStopHandler::class)
        ->arg('$handler', service(ServerManagerStopHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithWorkerStartHandler::class)
        ->arg('$handler', service(WorkerStartHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithWorkerStopHandler::class)
        ->arg('$handler', service(WorkerStopHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithWorkerErrorHandler::class)
        ->arg('$handler', service(WorkerErrorHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithWorkerExitHandler::class)
        ->arg('$handler', service(WorkerExitHandler::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithTaskHandler::class)
        ->arg('$handler', service(TaskHandler::class))
        ->arg('$configuration', service(HttpServerConfiguration::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithPipeMessageHandler::class)
        ->arg('$handler', service(PipeMessageHandler::class))
        ->arg('$configuration', service(HttpServerConfiguration::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(WithTaskFinishedHandler::class)
        ->arg('$handler', service(TaskFinishedHandler::class))
        ->arg('$configuration', service(HttpServerConfiguration::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(CallableChainConfiguratorFactory::class);

    $services->set(WithApiServerConfiguration::class)
        ->arg('$sockets', service(Sockets::class))
        ->arg('$requestHandler', service('swoole_bundle.server.api_server.request_handler'))
        ->tag('swoole_bundle.server_configurator');

    $services->set(ApiServerRequestHandler::class)
        ->arg('$apiServer', service(Api::class))
        ->arg('$metricsFormatterResolver', service(MetricsFormatterResolver::class));

    $services->set('swoole_bundle.server.api_server.request_handler', ExceptionRequestHandler::class)
        ->arg('$decorated', service(ApiServerRequestHandler::class))
        ->arg('$exceptionHandler', service(ExceptionHandler::class));

    $services->set('swoole_bundle.server.http_server.configurator_collection', GeneratedCollection::class)
        ->arg('$itemCollection', tagged_iterator('swoole_bundle.server_configurator'))
        ->arg('$items', []);

    $services->alias('swoole_bundle.session.table_storage', SwooleSessionStorage::class);

    $services->alias('swoole_bundle.session.table_storage_factory', SwooleSessionStorageFactory::class);

    $services->set('swoole_bundle.server.http_server.configurator.with_request_handler', WithRequestHandler::class)
        ->arg('$requestHandler', service(RequestHandler::class));

    $services->set(
        'swoole_bundle.server.http_server.configurator.with_limited_request_handler',
        WithRequestHandler::class
    )
        ->arg('$requestHandler', service(LimitedRequestHandler::class));

    $services->set('swoole_bundle.server.http_server.configurator.default_handler', WithServerStartHandler::class)
        ->arg('$handler', service(EventDispatchingServerStartHandler::class))
        ->arg('$configuration', service(HttpServerConfiguration::class))
        ->tag('swoole_bundle.server_configurator');

    $services->set(ProxyDirectoryHandler::class)
        ->arg('$fileSystem', service('swoole_bundle.filesystem'))
        ->arg('$proxyDir', '%swoole_bundle.service_proxy_cache_dir%');

    $services->set(FileLocatorFactory::class)
        ->arg('$directoryHandler', service(ProxyDirectoryHandler::class));

    $services->set('swoole_bundle.service_pool.locking', ChannelMutexFactory::class);

    $services->set('swoole_bundle.unmanaged_factory_first_time.locking', FirstTimeOnlyMutexFactory::class)
        ->arg('$wrapped', service('swoole_bundle.service_pool.locking'));

    // The lock UnmanagedFactoryInstantiator generates proxy classes under. Recursive by owner, the same
    // shape BlockingContainer uses for the first instantiation of a container service, and for the same
    // reason - see that property's docblock for why the container's own lock does not reach this.
    //
    // Not the first-time-only one above: that opens permanently once released, which is right for one
    // named factory method and wrong for a gate shared by every proxy class a worker ever generates.
    $services->set('swoole_bundle.unmanaged_factory_instantiation.locking', RecursiveOwnerMutexFactory::class)
        ->arg('$swoole', service(Swoole::class))
        ->arg('$wrapped', service('swoole_bundle.service_pool.locking'));

    $services->set(Instantiator::class)
        ->arg('$proxyGenerator', service(Generator::class));

    $services->set(UnmanagedFactoryInstantiator::class)
        ->arg('$proxyFactory', service('swoole_bundle.unmanaged_factory_proxy_factory'))
        ->arg('$instantiator', service(Instantiator::class))
        ->arg('$servicePoolContainer', service(ServicePoolContainer::class))
        ->arg('$limitLocking', service('swoole_bundle.service_pool.locking'))
        ->arg('$newInstanceLocking', service('swoole_bundle.unmanaged_factory_first_time.locking'))
        ->arg('$swoole', service(Swoole::class))
        ->arg('$instantiationLocking', service('swoole_bundle.unmanaged_factory_instantiation.locking'));

    $services->set('swoole_bundle.filesystem', Filesystem::class);

    // Registered here rather than with the HMR services, because both HMR and swoole:server:watch ask
    // it the same question and the watch command runs whether HMR is enabled or not. The path is the
    // kernel's own two parameters, so it is where this application really writes its container.
    $services->set(ContainerFreshness::class)
        ->arg('$containerFile', '%kernel.cache_dir%/%kernel.container_class%.php');

    $services->set(Generator::class)
        ->arg('$configuration', service('swoole_bundle.service_proxy_configuration'))
        ->arg('$swoole', service(Swoole::class));

    $services->set(
        'swoole_bundle.unmanaged_factory_proxy_factory',
        ReadonlyAwareAccessInterceptorValueHolderFactory::class,
    )
        ->arg('$configuration', service('swoole_bundle.service_proxy_configuration'));

    $services->set('swoole_bundle.service_proxy_configuration', Configuration::class)
        ->call('setGeneratorStrategy', [
            service('swoole_bundle.repository_proxy_file_writer_generator'),
        ])
        ->call('setProxiesTargetDir', [
            '%swoole_bundle.service_proxy_cache_dir%',
        ])
        ->call('setProxiesNamespace', [
            'SwooleBundleProxy',
        ])
        // A readonly class can only be proxied by a readonly proxy, and a readonly proxy cannot hold the
        // static property ProxyManager signs a proxy with - see ReadonlyAwareClassSignatureGenerator.
        // Every other proxy, ProxyManager's own factories' included, is signed and checked as before.
        ->call('setClassSignatureGenerator', [
            service(ReadonlyAwareClassSignatureGenerator::class),
        ])
        ->call('setSignatureChecker', [
            service(ReadonlyAwareSignatureChecker::class),
        ]);

    $services->set('swoole_bundle.service_proxy_signature_generator', SignatureGenerator::class);

    $services->set(ReadonlyAwareClassSignatureGenerator::class)
        ->arg('$signatureGenerator', service('swoole_bundle.service_proxy_signature_generator'));

    $services->set(ReadonlyAwareSignatureChecker::class)
        ->arg('$signatureGenerator', service('swoole_bundle.service_proxy_signature_generator'));

    $services->set('swoole_bundle.repository_proxy_file_writer_generator', FileWriterGeneratorStrategy::class)
        ->arg('$fileLocator', service('swoole_bundle.repository_proxy_file_locator'));

    $services->set('swoole_bundle.repository_proxy_file_locator', FileLocator::class)
        ->factory([
            service(FileLocatorFactory::class),
            'createFileLocator',
        ])
        ->arg('$proxiesDirectory', '%swoole_bundle.service_proxy_cache_dir%');

    $services->set(CoWrapper::class)
        ->arg('$servicePoolContainer', service(ServicePoolContainer::class));

    $services->set(ServicePoolContainer::class)
        ->arg('$poolEntries', [])
        ->arg('$swoole', service(Swoole::class));

    $services->set(EntityManagerStabilityChecker::class)
        ->tag('swoole_bundle.stability_checker');

    $services->set(ConnectionStabilityChecker::class)
        ->tag('swoole_bundle.stability_checker');

    $services->set(EventDispatcherStabilityChecker::class)
        ->tag('swoole_bundle.stability_checker');

    $services->set(TraceableEventDispatcherStabilityChecker::class)
        ->tag('swoole_bundle.stability_checker');

    $services->set(HttpKernelTraceableEventDispatcherStabilityChecker::class)
        ->tag('swoole_bundle.stability_checker');

    $services->set(ConnectionDisposer::class)
        ->tag('swoole_bundle.disposer');

    $services->set(KernelCloner::class)
        ->arg('$kernel', service('kernel_original'));

    $services->set('kernel_original', KernelInterface::class)
        ->public();

    $services->set('kernel_proxy', Kernel::class)
        ->factory([service(KernelCloner::class), 'clone']);

    $services->set(OpenSwooleMetricsProvider::class)
        ->tag('swoole_bundle.metrics_provider', [
            'extension' => Extension::OPENSWOOLE,
        ]);

    $services->set(SwooleMetricsProvider::class)
        ->tag('swoole_bundle.metrics_provider', [
            'extension' => Extension::SWOOLE,
        ]);

    $services->set(SystemMetricsProviderRegistry::class)
        ->arg('$system', service(System::class))
        ->arg('$metricsProviders', tagged_iterator(tag: 'swoole_bundle.metrics_provider', indexAttribute: 'extension'));

    $services->set(MetricsProvider::class)
        ->factory([
            service(SystemMetricsProviderRegistry::class),
            'get',
        ]);

    $services->set(JsonMetricsFormatter::class)
        ->tag('swoole_bundle.metrics_formatter', [
            'priority' => 0,
        ]);

    $services->set(OpenMetricsFormatter::class)
        ->arg('$metricsProvider', service(MetricsProvider::class))
        ->tag('swoole_bundle.metrics_formatter', [
            'priority' => 10,
        ]);

    $services->set(MetricsFormatterResolver::class)
        ->arg('$formatters', tagged_iterator('swoole_bundle.metrics_formatter'))
        ->arg('$default', service(JsonMetricsFormatter::class));

    $services->set(SystemSwooleFactory::class)
        ->factory([SystemSwooleFactory::class, 'newFactoryInstance']);

    $services->set(Swoole::class)
        ->factory([
            service(SystemSwooleFactory::class),
            'newInstance',
        ])
        ->public();

    $services->set(HttpServerFactory::class)
        ->arg('$swoole', service(Swoole::class));

    // Registered whether or not any task worker commands are configured: the command a log line belongs
    // to is asked for by anything that logs, and a console command run from a supervisor is an answer
    // this can give without a server being involved at all.
    $services->set(RunningCommand::class)
        ->arg('$swoole', service(Swoole::class))
        ->public();

    // EXPERIMENTAL. Registered whether or not task worker commands are configured, for the same reason:
    // a command written against it has to run unchanged under a supervisor, where it answers no and the
    // command's own signal handling does the stopping. The stop signal only exists alongside commands.
    $services->set(StopCheck::class)
        ->arg('$swoole', service(Swoole::class))
        ->arg('$stopSignal', service(WorkerStopSignal::class)->nullOnInvalid());

    $services->set(LockingLoader::class)
        ->arg(
            '$mutex',
            inline_service(ChannelMutex::class)
                ->factory([service('swoole_bundle.service_pool.locking'), 'newMutex']),
        );

    $services->set(LockingConfigCacheFactory::class)
        ->arg(
            '$mutex',
            inline_service(ChannelMutex::class)
                ->factory([service('swoole_bundle.service_pool.locking'), 'newMutex']),
        );

    // What a write queue's consumer holds - a log file - is kept from a worker's start until it begins to exit,
    // which is what lets it go: an exiting worker waits for its coroutines.
    $services->set(ConsumerRetention::class)
        ->tag('kernel.event_listener', [
            'event' => WorkerStartedEvent::NAME,
            'method' => 'retain',
        ])
        ->tag('kernel.event_listener', [
            'event' => WorkerExitedEvent::NAME,
            'method' => 'release',
        ]);
};
