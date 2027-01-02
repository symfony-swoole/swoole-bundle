<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection;

use Composer\InstalledVersions;
use Egulias\EmailValidator\EmailValidator;
use Exception;
use Monolog\Formatter\LineFormatter;
use Override;
use ReflectionMethod;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\BlackfireProfiler;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\ExtensionProbeFactory;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\ProbeFactory;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler as BlackfireProfilerInterface;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\WithProfiler;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemWebSocketFrames;
use SwooleBundle\SwooleBundle\Bridge\Log\AccessLogFormatter;
use SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter;
use SwooleBundle\SwooleBundle\Bridge\Monolog\WorkerContextProcessor;
use SwooleBundle\SwooleBundle\Bridge\Monolog\WorkerIdentity;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\WebSocketHandlersPass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\EventDispatcher\DebugClassLoaderOverridingWorkerStartHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Disposer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\DrainServicePoolsOnWorkerExit;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\ErrorHandler\ErrorHandlerResetter;
use SwooleBundle\SwooleBundle\Bridge\Symfony\ErrorHandler\ErrorResponder;
use SwooleBundle\SwooleBundle\Bridge\Symfony\ErrorHandler\ExceptionHandlerFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\ErrorHandler\SymfonyExceptionHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\ErrorHandler\ThrowableHandlerFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\AccessLogOnKernelTerminate;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\CloudFrontRequestFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\RequestFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\TrustAllProxiesRequestHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\ContextReleasingHttpKernelRequestHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\HttpKernelRequestHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ExceptionLoggingTransportHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ResetServicePoolsBetweenMessages;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ServiceResettingTransportHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Mime\MimeAddressValidatorInstaller;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\ApplicationCommandResolver;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\CommandGroupRunner;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\Exception\CommandNotRunnable;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\Exception\TooFewTaskWorkersForCommands;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\Exception\WorkerMaxRequestUnsupported;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\LongRunningCommandsWorkerStartHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RaiseStopSignalOnTaskWorkerExit;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RaiseStopSignalOnWorkerShutdown;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RefuseMaxRequestWithBlockingCommands;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RefuseTooFewTaskWorkersForCommands;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RunningCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\StopCheck;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\StopMessengerWorkerOnShutdown;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\StreamCommandOutputFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\TaskWorkerCommands;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\TaskWorkerFailure;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\WithWorkerStopSignal;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\WorkerRetirement;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\WorkerStopSignal;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketRouteLoader;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketUpgradeController;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketUpgradeResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\Apm;
use SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\RequestDataProvider;
use SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\RequestProfiler;
use SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\TidewaysMiddlewareFactory;
use SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\WithApm;
use SwooleBundle\SwooleBundle\Bridge\Xdebug\AttachXdebugRequestHandler;
use SwooleBundle\SwooleBundle\Bridge\Xdebug\AttachXdebugTaskHandler;
use SwooleBundle\SwooleBundle\Bridge\Xdebug\AttachXdebugWorkerStartHandler;
use SwooleBundle\SwooleBundle\Bridge\Xdebug\NativeXdebugClient;
use SwooleBundle\SwooleBundle\Bridge\Xdebug\RequestAttachMode;
use SwooleBundle\SwooleBundle\Bridge\Xdebug\XdebugClient;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Common\Adapter\WebSocketFrames;
use SwooleBundle\SwooleBundle\Common\System\System;
use SwooleBundle\SwooleBundle\Server\Api\Api;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use SwooleBundle\SwooleBundle\Server\Configurator\WithHealthEvaluatorProcess;
use SwooleBundle\SwooleBundle\Server\Configurator\WithHealthProcess;
use SwooleBundle\SwooleBundle\Server\Health\HealthCheck;
use SwooleBundle\SwooleBundle\Server\Health\HealthReporter;
use SwooleBundle\SwooleBundle\Server\Health\HealthStatusTable;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareInjector;
use SwooleBundle\SwooleBundle\Server\RequestHandler\AdvancedStaticFilesServer;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ConcurrencyLimitingRequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\ExceptionHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\JsonExceptionHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\ProductionExceptionHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\ContainerFreshness;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\HotModuleReloader;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\HotModuleReloadTimer;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\InotifyHMR;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\NonReloadableCodeFreshness;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\NonReloadableFiles;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\RestartAwareHotModuleReloader;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\StatHMR;
use SwooleBundle\SwooleBundle\Server\TaskHandler\TaskHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\CoroutineLimitLiftingWorkerStartHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\HMRWorkerExitHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\HMRWorkerStartHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerExitHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStartHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStopHandler;
use SwooleBundle\SwooleBundle\WebSocket\AsWebSocketHandler;
use SwooleBundle\SwooleBundle\WebSocket\Server\ConnectionLog;
use SwooleBundle\SwooleBundle\WebSocket\Server\ConnectionTable;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handlers;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handshakes;
use SwooleBundle\SwooleBundle\WebSocket\Server\SharedConnections;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketMetrics;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketMetricsApi;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketServer;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketSettings;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketWorkerExitHandler;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketWorkerStartHandler;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketWorkerStopHandler;
use SwooleBundle\SwooleBundle\WebSocket\Server\WithWebSocketServer;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketConnections;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Mime\Address;
use Tideways\Profiler as TidewaysProfiler;
use ZEngine\Core;

/**
 * @phpstan-type SwooleSettings = array{
 *   hook_flags?: int,
 *   max_coroutine?: int,
 *   fiber_context?: 'auto'|'off'|'on',
 * }
 * @phpstan-type HttpServerRuntimeConfig = array{
 *   serve_static: 'auto'|'off'|'advanced'|'default',
 *   public_dir: string,
 *   log_level: 'auto'|'debug'|'trace'|'info'|'notice'|'warning'|'error',
 *   enable_coroutine: bool,
 *   upload_tmp_dir: string,
 *   user: string,
 *   group: string,
 *   http_compression: bool,
 *   http_compression_level: int,
 *   worker_max_request?: int|string,
 *   dispatch_mode?: string|null,
 * }
 * @phpstan-type TaskWorkerServicesConfig = array{
 *   reset_handler: bool,
 * }
 * @phpstan-type TaskWorkerConfig = array{
 *   services: TaskWorkerServicesConfig,
 *   settings: array{
 *     worker_count: int|string|null,
 *   },
 *   commands?: array<int, list<string>>,
 * }
 * @phpstan-type PlatformConfig = array{
 *   logging: array{
 *     worker_context: bool,
 *   },
 *   fiber_context: array{
 *     enabled: 'auto'|'off'|'on',
 *   },
 *   xdebug?: array{
 *     enabled: bool,
 *     requests: 'off'|'trigger'|'always',
 *     workers: bool,
 *     tasks: bool,
 *   },
 *   coroutines: array{
 *     enabled: bool,
 *     max_concurrency?: int|null,
 *     max_queued_requests?: int|null,
 *     max_coroutines: int,
 *     max_service_instances?: int|null,
 *     max_idle_service_instances?: int|null,
 *     stateful_services?: array<string>,
 *     compile_processors?: array<string>,
 *     doctrine_processor_config?: array<string, string>,
 *   },
 * }
 * @phpstan-type ServicesConfig = array{
 *   debug_handler: bool,
 *   cloudfront_proto_header_handler: bool,
 *   trust_all_proxies_handler: bool,
 *   blackfire_profiler: bool|null,
 *   blackfire_monitoring: bool|null,
 *   tideways_apm: array{
 *     enabled: bool,
 *     service_name: string,
 *   },
 *   access_log: array{
 *     enabled: bool,
 *     format: string|null,
 *     register_monolog_formatter_service: bool,
 *     monolog_formatter_service_name?: string,
 *     monolog_formatter_format?: string,
 *   },
 * }
 * @phpstan-type ExceptionHandlerConfig = array{
 *   handler_id: string,
 *   type: 'auto'|'json'|'symfony'|'custom'|'production',
 *   verbosity: 'auto'|'verbose'|'default'|'trace',
 * }
 * @phpstan-type HmrConfig = array{
 *   enabled: 'off'|'auto'|'inotify'|'stat'|'external',
 *   file_path?: string,
 * }
 * @phpstan-type HealthcheckConfig = array{
 *   enabled: bool,
 *   host: string,
 *   port: int,
 *   path: string,
 *   checks: array{
 *     interval: int,
 *     staleness_threshold: int,
 *   },
 * }
 * @phpstan-type WebSocketConfig = array{
 *   enabled: bool,
 *   host: string,
 *   port: int,
 *   handlers: array<string, array{service: string, concurrent: bool}>,
 *   settings: array{
 *     max_frame_size: int,
 *     ping_interval: int,
 *     idle_timeout: int,
 *     subprotocols: list<string>,
 *     buffer_high_watermark: int,
 *     buffer_low_watermark: int,
 *     max_connections: int,
 *     max_pending_messages: int,
 *   },
 * }
 * @phpstan-type HttpServerConfig = array{
 *   running_mode: string,
 *   api: array{
 *     enabled: bool,
 *     host: string,
 *     port: int,
 *   },
 *   healthcheck: HealthcheckConfig,
 *   websocket: WebSocketConfig,
 *   hmr: HmrConfig,
 *   host: string,
 *   port: int,
 *   trusted_proxies: array<string>,
 *   trusted_hosts: array<string>,
 *   settings: HttpServerRuntimeConfig,
 *   socket_type: int,
 *   ssl_enabled: bool,
 *   static: array{
 *     strategy: 'auto'|'off'|'advanced'|'default',
 *     public_dir: string,
 *     mime_types: array<string, string>,
 *   },
 *   services: ServicesConfig,
 *   exception_handler: ExceptionHandlerConfig,
 * }
 * @phpstan-type SessionConfig = array{
 *   max_data_bytes: int,
 *   max_active_sessions: int,
 * }
 * @phpstan-type BundleConfig = array{
 *   http_server: HttpServerConfig,
 *   task_worker?: TaskWorkerConfig,
 *   platform?: PlatformConfig,
 *   session?: SessionConfig,
 * }
 */
final class SwooleExtension extends Extension
{
    /**
     * The validator every Symfony\Component\Mime\Address ends up validating through, once
     * MimeAddressValidatorInstaller has put it there. Registered rather than reused from anywhere,
     * because symfony/mime keeps no service for it - the class builds one for itself.
     */
    private const string MIME_EMAIL_VALIDATOR_ID = 'swoole_bundle.mime.email_validator';

    /**
     * @param array<BundleConfig> $configs
     * @throws Exception
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = Configuration::fromTreeBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.php');
        $loader->load('commands.php');

        $container->registerForAutoconfiguration(Bootable::class)
            ->addTag('swoole_bundle.bootable_service');
        $container->registerForAutoconfiguration(Configurator::class)
            ->addTag('swoole_bundle.server_configurator');
        $container->registerForAutoconfiguration(HealthCheck::class)
            ->addTag(ContainerConstants::TAG_HEALTH_CHECK);

        // Whatever the pools hold goes while the worker's reactor is still there to run a coroutine in - see the
        // handler. Cheap when coroutines are off: there are no pools to drain.
        $container->register(DrainServicePoolsOnWorkerExit::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$servicePools', new Reference(ServicePoolContainer::class))
            ->setArgument('$swoole', new Reference(Swoole::class))
            ->setArgument('$decorated', new Reference(DrainServicePoolsOnWorkerExit::class . '.inner'))
            ->setDecoratedService(WorkerExitHandler::class);

        // Not tied to the task worker: a messenger worker keeps one coroutine - or none at all - across
        // every message it handles either way, so the pools need resetting between them wherever
        // messenger:consume is run from.
        if (class_exists(WorkerMessageReceivedEvent::class)) {
            $container->register(ResetServicePoolsBetweenMessages::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$servicePoolContainer', new Reference(ServicePoolContainer::class))
                ->addTag('kernel.event_subscriber');
        }

        /** @var BundleConfig $config */
        $config = $this->processConfiguration($configuration, $configs);

        $runningMode = $config['http_server']['running_mode'];

        $maxConcurrency = null;

        if (isset($config['platform']['coroutines']['max_concurrency'])) {
            $maxConcurrency = $config['platform']['coroutines']['max_concurrency'];
        }

        $fiberContext = 'auto';

        if (isset($config['platform']['fiber_context']['enabled'])) {
            $fiberContext = $config['platform']['fiber_context']['enabled'];
        }

        $this->configureXdebug($config['platform']['xdebug'] ?? null, $container);
        $this->configureLogging($config['platform']['logging'] ?? null, $container);

        $swooleSettings = isset($config['platform'])
            ? $this->configurePlatform($config['platform'], $maxConcurrency, $container)
            : [];
        $swooleSettings += $this->configureHttpServer($config['http_server'], $container);
        $swooleSettings += isset($config['task_worker'])
            ? $this->configureTaskWorker(
                $config['task_worker'],
                $config['http_server']['settings']['worker_max_request'] ?? 0,
                $container,
            )
            : [];
        $this->configureSession($config['session'] ?? [], $container);
        $this->assignSwooleConfiguration($swooleSettings, $runningMode, $maxConcurrency, $fiberContext, $container);
    }

    #[Override]
    public function getAlias(): string
    {
        return 'swoole';
    }

    /**
     * @param BundleConfig $config
     */
    #[Override]
    public function getConfiguration(array $config, ContainerBuilder $container): Configuration
    {
        return Configuration::fromTreeBuilder();
    }

    /**
     * Registers the monolog processor that says which worker, coroutine and command a line came from.
     *
     * Not part of configurePlatform() for the same reason xdebug is not: it returns as soon as it sees
     * coroutines disabled, and a server without them still writes one log from several processes.
     *
     * Off unless asked for. Everything here lands in the `extra` of every record, which the default
     * formatter prints - so turning it on unasked would change what every line of an existing
     * application's log looks like.
     *
     * @param array{worker_context: bool}|null $config
     */
    private function configureLogging(?array $config, ContainerBuilder $container): void
    {
        if ($config === null || !$config['worker_context']) {
            return;
        }

        $container->register(WorkerIdentity::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->addTag('kernel.event_listener', [
                'event' => WorkerStartedEvent::NAME,
                'method' => 'onWorkerStarted',
            ]);

        // Both tags land on the service registered in services.php, which exists whether or not this
        // processor does: what a task worker is running is recorded by the runner either way.
        $container->getDefinition(RunningCommand::class)
            ->addTag('kernel.event_listener', [
                'event' => ConsoleEvents::COMMAND,
                'method' => 'recordConsoleCommand',
            ])
            // A worker inherits the master's `swoole:server:run` through the fork, and nothing it goes
            // on to do belongs to that command.
            ->addTag('kernel.event_listener', [
                'event' => WorkerStartedEvent::NAME,
                'method' => 'forget',
            ]);

        $container->register(WorkerContextProcessor::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$worker', new Reference(WorkerIdentity::class))
            ->setArgument('$runningCommand', new Reference(RunningCommand::class))
            ->setArgument('$swoole', new Reference(Swoole::class))
            ->addTag('monolog.processor');
    }

    /**
     * EXPERIMENTAL. Registers the handlers that open step-debugging sessions from PHP.
     *
     * Deliberately not part of configurePlatform(), which returns as soon as it sees coroutines
     * disabled: debugging is orthogonal to them, and a server without coroutines needs this just as
     * much - more, if anything, since a blocking task worker is then the only place its commands run.
     *
     * Nothing here is conditional on the extension being loaded. That check belongs at runtime and is
     * XdebugClient's; deciding it here would bake the answer into a compiled container that outlives
     * the process it was compiled in, which is precisely what happens when a debugger is switched on
     * by recreating a container against a warm cache.
     *
     * @param array{enabled: bool, requests: 'always'|'off'|'trigger', workers: bool, tasks: bool}|null $config
     * @see \SwooleBundle\SwooleBundle\Bridge\Xdebug\XdebugClient for why PHP has to do the attaching
     * @see docs/swoole-xdebug.md
     */
    private function configureXdebug(?array $config, ContainerBuilder $container): void
    {
        if ($config === null || !$config['enabled']) {
            return;
        }

        $container->register(NativeXdebugClient::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false);

        // Aliased rather than referenced directly, so that an application - or a test fixture - can
        // put its own implementation behind the handlers without touching them.
        $container->setAlias(XdebugClient::class, NativeXdebugClient::class)
            ->setPublic(false);

        $requests = RequestAttachMode::from($config['requests']);

        if ($requests !== RequestAttachMode::Off) {
            // Outermost of the whole chain, ahead of the handler that establishes the coroutine
            // context at -1000. A session opened here is open for everything that follows without
            // exception - the context handler, the static file server, the kernel - so a breakpoint
            // can be put anywhere a request reaches, this bundle's own handlers included. Nothing
            // about attaching depends on the coroutine context existing first.
            $container->register(AttachXdebugRequestHandler::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$decorated', new Reference(AttachXdebugRequestHandler::class . '.inner'))
                ->setArgument('$xdebug', new Reference(XdebugClient::class))
                ->setArgument('$mode', $requests)
                ->setDecoratedService(RequestHandler::class, null, -1100);
        }

        if ($config['workers']) {
            // Outermost of the worker start handlers, so the session is open before any of them runs -
            // including the one that hands a task worker its long running command and never returns.
            $container->register(AttachXdebugWorkerStartHandler::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$xdebug', new Reference(XdebugClient::class))
                ->setArgument('$decorated', new Reference(AttachXdebugWorkerStartHandler::class . '.inner'))
                ->setDecoratedService(WorkerStartHandler::class, null, -1000);
        }

        if (!$config['tasks']) {
            return;
        }

        // Inside the handler that resets services between tasks (-10000) and outside the rest, so a
        // breakpoint sees the task the way the application will.
        $container->register(AttachXdebugTaskHandler::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$decorated', new Reference(AttachXdebugTaskHandler::class . '.inner'))
            ->setArgument('$xdebug', new Reference(XdebugClient::class))
            ->setDecoratedService(TaskHandler::class, null, -9999);
    }

    /**
     * @param PlatformConfig $config
     * @return SwooleSettings
     */
    private function configurePlatform(array $config, ?int $maxConcurrency, ContainerBuilder $container): array
    {
        $swooleSettings = [];
        $coroutineSettings = $config['coroutines'];

        if (!$coroutineSettings['enabled']) {
            return $swooleSettings;
        }

        if (!class_exists(Core::class)) {
            throw new RuntimeException('Please install lisachenko/z-engine to use coroutines');
        }

        $swooleSettings['hook_flags'] = SystemSwooleFactory::newFactoryInstance()->newInstance()
            ->coroutineHookFlags();
        $swooleSettings['max_coroutine'] = $coroutineSettings['max_coroutines'];
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, true);
        $this->registerSymfonyErrorHandler($container, 'To be able to use coroutines');
        $maxServiceInstances = $maxConcurrency ?? $swooleSettings['max_coroutine'];

        if (isset($coroutineSettings['max_service_instances'])) {
            $maxServiceInstances = $coroutineSettings['max_service_instances'];
        }

        $container->setParameter(ContainerConstants::PARAM_COROUTINES_MAX_SVC_INSTANCES, $maxServiceInstances);

        if ($maxConcurrency !== null) {
            // Outermost of the request handlers, outside even the xdebug handler (-1100): a request turned
            // away costs nothing but its 503, and one waiting has not started anything yet. As many may wait as run,
            // unless max_queued_requests says otherwise: a worker then holds at most twice max_concurrency requests.
            $container->register(ConcurrencyLimitingRequestHandler::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$decorated', new Reference(ConcurrencyLimitingRequestHandler::class . '.inner'))
                ->setArgument('$maxConcurrency', $maxConcurrency)
                ->setArgument('$maxQueued', $coroutineSettings['max_queued_requests'] ?? $maxConcurrency)
                ->setDecoratedService(RequestHandler::class, null, -3000);

            // Outermost of the worker start handlers, so an http worker has the runtime's limit lifted before anything
            // of it starts a coroutine.
            $container->register(CoroutineLimitLiftingWorkerStartHandler::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$decorated', new Reference(CoroutineLimitLiftingWorkerStartHandler::class . '.inner'))
                ->setDecoratedService(WorkerStartHandler::class, null, -3000);
        }

        $container->setParameter(
            ContainerConstants::PARAM_COROUTINES_MAX_IDLE_SVC_INSTANCES,
            $coroutineSettings['max_idle_service_instances'] ?? null,
        );

        if (isset($coroutineSettings['stateful_services'])) {
            $container->setParameter(
                ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES,
                $coroutineSettings['stateful_services']
            );
        }

        if (isset($coroutineSettings['compile_processors'])) {
            $container->setParameter(
                ContainerConstants::PARAM_COROUTINES_COMPILE_PROCESSORS,
                $coroutineSettings['compile_processors']
            );
        }

        $container->registerForAutoconfiguration(StabilityChecker::class)
            ->addTag(ContainerConstants::TAG_STABILITY_CHECKER);
        $container->registerForAutoconfiguration(Disposer::class)
            ->addTag(ContainerConstants::TAG_DISPOSER);

        if (isset($coroutineSettings['doctrine_processor_config'])) {
            $container->setParameter(
                ContainerConstants::PARAM_COROUTINES_DOCTRINE_COMPILE_PROCESSOR_CONFIG,
                $coroutineSettings['doctrine_processor_config']
            );
        }

        return $swooleSettings;
    }

    /**
     * @param HttpServerConfig $config
     * @return HttpServerRuntimeConfig
     * @throws ServiceNotFoundException
     */
    private function configureHttpServer(array $config, ContainerBuilder $container): array
    {
        $this->configureHttpServerServices($config['services'], $container);
        $this->configureExceptionHandler($config['exception_handler'], $container);

        $container->setParameter('swoole.http_server.trusted_proxies', $config['trusted_proxies']);
        $container->setParameter('swoole.http_server.trusted_hosts', $config['trusted_hosts']);
        $container->setParameter('swoole.http_server.api.host', $config['api']['host']);
        $container->setParameter('swoole.http_server.api.port', $config['api']['port']);

        return $this->prepareHttpServerConfiguration($config, $container);
    }

    /**
     * @param ExceptionHandlerConfig $config
     */
    private function configureExceptionHandler(array $config, ContainerBuilder $container): void
    {
        [
            'handler_id' => $handlerId,
            'type' => $type,
            'verbosity' => $verbosity,
        ] = $config;

        if ($type === 'auto') {
            $type = $this->isProd($container) ? 'production' : 'json';
        }

        switch ($type) {
            case 'json':
                $class = JsonExceptionHandler::class;

                break;
            case 'symfony':
                $this->configureSymfonyExceptionHandler($container);
                $class = SymfonyExceptionHandler::class;

                break;
            case 'custom':
                $class = $handlerId;

                break;
            default: // case 'production'
                $class = ProductionExceptionHandler::class;

                break;
        }

        $container->setAlias(ExceptionHandler::class, $class);

        if ($verbosity === 'auto') {
            if ($this->isProd($container)) {
                $verbosity = 'production';
            } elseif ($this->isDebug($container)) {
                $verbosity = 'trace';
            } else {
                $verbosity = 'verbose';
            }
        }

        $container->getDefinition(JsonExceptionHandler::class)
            ->setArgument('$verbosity', $verbosity);
    }

    /**
     * @param HttpServerConfig $config
     * @return HttpServerRuntimeConfig
     */
    private function prepareHttpServerConfiguration(array $config, ContainerBuilder $container): array
    {
        [
            'api' => $api,
            'healthcheck' => $healthcheck,
            'hmr' => $hmr,
            'host' => $host,
            'port' => $port,
            'settings' => $settings,
            'socket_type' => $socketType,
            'ssl_enabled' => $sslEnabled,
            'static' => $static,
        ] = $config;

        if ($static['strategy'] === 'auto') {
            $static['strategy'] = $this->isDebugOrNotProd($container) ? 'advanced' : 'off';
        }

        if ($static['strategy'] === 'advanced') {
            $mimeTypes = $static['mime_types'];
            $container->register(AdvancedStaticFilesServer::class)
                ->addArgument(new Reference(AdvancedStaticFilesServer::class . '.inner'))
                ->addArgument(new Reference(HttpServerConfiguration::class))
                ->addArgument($mimeTypes)
                ->addTag('swoole_bundle.bootable_service')
                ->setDecoratedService(RequestHandler::class, null, -60);
        }

        $settings['serve_static'] = $static['strategy'];
        $settings['public_dir'] = $static['public_dir'];

        if ($settings['log_level'] === 'auto') {
            $settings['log_level'] = $this->isDebug($container) ? 'debug' : 'notice';
        }

        if ((bool) $container->getParameter(ContainerConstants::PARAM_COROUTINES_ENABLED)) {
            $settings['enable_coroutine'] = true;

            $kernelProxy = $container->findDefinition('kernel_proxy');
            $kernelProxy->setPublic(true);

            $requestHandler = $container->findDefinition(HttpKernelRequestHandler::class);
            $requestHandler->setArgument('$kernel', new Reference('kernel_proxy'));

            $coroutineKernelHandler = $container->findDefinition(ContextReleasingHttpKernelRequestHandler::class);
            $coroutineKernelHandler->setArgument(
                '$decorated',
                new Reference(ContextReleasingHttpKernelRequestHandler::class . '.inner')
            );
            $coroutineKernelHandler->setDecoratedService(RequestHandler::class, null, -1000);

            // Only where the application has symfony/mime, and with it the validator Address reaches
            // for. Both are checked: Address throws when egulias is missing, so an application can have
            // the one without the other, and StatelessEmailValidator extends the class that would then
            // not be there to extend.
            if (class_exists(Address::class) && class_exists(EmailValidator::class)) {
                // A service of its own, tagged like any other stateful one, so StatefulServicesPass
                // gives it a pool and hands out a proxy - and the limit, the locking and the release
                // between coroutines are configured where every other pooled service configures them.
                $container->register(self::MIME_EMAIL_VALIDATOR_ID, EmailValidator::class)
                    ->setPublic(false)
                    ->setAutoconfigured(false)
                    ->addTag(ContainerConstants::TAG_STATEFUL_SERVICE);

                $container->register(MimeAddressValidatorInstaller::class)
                    ->setPublic(false)
                    ->setAutoconfigured(false)
                    ->setArgument('$validator', new Reference(self::MIME_EMAIL_VALIDATOR_ID))
                    ->addTag('swoole_bundle.bootable_service');
            }

            if ($this->isDebug($container) && PHP_OS_FAMILY === 'Darwin') {
                $container->register(DebugClassLoaderOverridingWorkerStartHandler::class)
                    ->setDecoratedService(WorkerStartHandler::class, null, -100)
                    ->setArgument(
                        '$decorated',
                        new Reference(DebugClassLoaderOverridingWorkerStartHandler::class . '.inner'),
                    );
            }
        }

        if ($hmr['enabled'] === 'auto') {
            $hmr['enabled'] = $this->resolveAutoHMR();
        }

        $sockets = $container->getDefinition(Sockets::class)
            ->addArgument(new Definition(Socket::class, [$host, $port, $socketType, $sslEnabled]));

        if ($api['enabled']) {
            $sockets->addArgument(new Definition(Socket::class, [$api['host'], $api['port']]));
        }

        if ($healthcheck['enabled']) {
            $this->configureHttpServerHealthcheck($healthcheck, $container);
        }

        $this->configureHttpServerHMR($hmr, $container);
        $this->configureWebSocket($config['websocket'], $config, $container);

        return $settings;
    }

    /**
     * @param HealthcheckConfig $healthcheck
     */
    private function configureHttpServerHealthcheck(array $healthcheck, ContainerBuilder $container): void
    {
        $container->register(HealthStatusTable::class)
            ->setFactory([HealthStatusTable::class, 'forChecks'])
            ->setArgument('$checkCount', 0);

        $container->register(HealthReporter::class)
            ->setArgument('$table', new Reference(HealthStatusTable::class))
            ->setArgument('$stalenessThreshold', $healthcheck['checks']['staleness_threshold']);

        $container->register(WithHealthEvaluatorProcess::class)
            ->setArgument('$table', new Reference(HealthStatusTable::class))
            ->setArgument('$checks', new TaggedIteratorArgument(ContainerConstants::TAG_HEALTH_CHECK))
            ->setArgument('$interval', $healthcheck['checks']['interval'])
            ->addTag('swoole_bundle.server_configurator');

        $container->register(WithHealthProcess::class)
            ->setArgument('$socket', new Definition(Socket::class, [$healthcheck['host'], $healthcheck['port']]))
            ->setArgument('$reporter', new Reference(HealthReporter::class))
            ->setArgument('$path', $healthcheck['path'])
            ->addTag('swoole_bundle.server_configurator');
    }

    /**
     * Registers the WebSocket port: its socket, the server behind it and the handshake's pieces in the kernel.
     * The handlers themselves - from this configuration and from the #[AsWebSocketHandler] attribute - are put
     * together by WebSocketHandlersPass, once every service of the application is known.
     *
     * @param WebSocketConfig $webSocket
     * @param HttpServerConfig $httpServer
     */
    private function configureWebSocket(array $webSocket, array $httpServer, ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(
            AsWebSocketHandler::class,
            static function (ChildDefinition $definition, AsWebSocketHandler $attribute): void {
                $definition->addTag(ContainerConstants::TAG_WEBSOCKET_HANDLER, [
                    'path' => $attribute->path,
                    'concurrent' => $attribute->concurrent,
                ]);
            },
        );
        $container->setParameter(ContainerConstants::PARAM_WEBSOCKET_PATHS, []);

        if (!$webSocket['enabled']) {
            return;
        }

        // The events of a connection have to reach the worker that holds it. These two modes hand every request
        // or frame to whichever worker is free.
        $dispatchMode = $httpServer['settings']['dispatch_mode'] ?? null;
        if (in_array($dispatchMode, ['round_robin', 'preemptive'], true)) {
            throw new InvalidConfigurationException(sprintf(
                'swoole.http_server.websocket cannot be used with swoole.http_server.settings.dispatch_mode "%s": '
                . 'the frames of one connection would reach different workers. Use "fixed", "ip" or "uid".',
                $dispatchMode,
            ));
        }

        $settings = $webSocket['settings'];

        $container->getDefinition(Sockets::class)
            ->addMethodCall('changeWebSocketSocket', [
                new Definition(Socket::class, [$webSocket['host'], $webSocket['port']]),
            ]);

        $container->register(WebSocketSettings::class)
            ->setPublic(false)
            ->setArgument('$maxFrameSize', $settings['max_frame_size'])
            ->setArgument('$pingInterval', $settings['ping_interval'])
            ->setArgument('$idleTimeout', $settings['idle_timeout'])
            ->setArgument('$subprotocols', $settings['subprotocols'])
            ->setArgument('$bufferHighWatermark', $settings['buffer_high_watermark'])
            ->setArgument('$bufferLowWatermark', $settings['buffer_low_watermark'])
            ->setArgument('$maxConnections', $settings['max_connections'])
            ->setArgument('$maxPendingMessages', $settings['max_pending_messages']);

        $container->register(WebSocketFrames::class)
            ->setPublic(false)
            ->setFactory([SystemWebSocketFrames::class, 'create'])
            ->setArgument('$system', new Reference(System::class));

        $container->register(Handshakes::class)
            ->setPublic(false)
            ->setArgument('$swoole', new Reference(Swoole::class));

        $container->register(ConnectionTable::class)
            ->setPublic(false)
            ->setArgument('$maxConnections', $settings['max_connections']);

        $container->register(WebSocketMetrics::class)
            ->setPublic(false)
            ->setArgument('$connections', new Reference(ConnectionTable::class));

        // The locator and the paths are WebSocketHandlersPass's to fill in.
        $container->register(Handlers::class)
            ->setPublic(false)
            ->setArgument('$locator', null)
            ->setArgument('$concurrentByPath', []);
        $container->setParameter(WebSocketHandlersPass::PARAM_CONFIGURED_HANDLERS, $webSocket['handlers']);

        $webSocketServer = $container->register(WebSocketServer::class)
            ->setPublic(false)
            ->setArgument('$httpServer', new Reference(HttpServer::class))
            ->setArgument('$swoole', new Reference(Swoole::class))
            ->setArgument('$frames', new Reference(WebSocketFrames::class))
            ->setArgument('$handshakes', new Reference(Handshakes::class))
            ->setArgument('$handlers', new Reference(Handlers::class))
            ->setArgument('$table', new Reference(ConnectionTable::class))
            ->setArgument('$settings', new Reference(WebSocketSettings::class))
            ->setArgument('$kernelRequestHandler', new Reference(RequestHandler::class))
            ->setArgument('$coWrapper', new Reference(CoWrapper::class))
            ->setArgument('$metrics', new Reference(WebSocketMetrics::class))
            ->setArgument(
                '$logger',
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            )
            ->addTag('monolog.logger', ['channel' => 'swoole']);

        if ($httpServer['services']['access_log']['enabled']) {
            $container->register(ConnectionLog::class)
                ->setPublic(false)
                ->setArgument('$accessLogLogger', new Reference('logger'))
                ->addTag('monolog.logger', ['channel' => 'swoole.access_log']);
            $webSocketServer->setArgument('$connectionLog', new Reference(ConnectionLog::class));
        }

        $container->register(SharedConnections::class)
            ->setPublic(false)
            ->setArgument('$httpServer', new Reference(HttpServer::class))
            ->setArgument('$webSocketServer', new Reference(WebSocketServer::class))
            ->setArgument('$table', new Reference(ConnectionTable::class))
            ->setArgument('$handlers', new Reference(Handlers::class))
            ->setArgument('$frames', new Reference(WebSocketFrames::class))
            ->setArgument('$metrics', new Reference(WebSocketMetrics::class));
        $container->setAlias(WebSocketConnections::class, SharedConnections::class)
            ->setPublic(true);

        $container->register(WithWebSocketServer::class)
            ->setPublic(false)
            ->setArgument('$sockets', new Reference(Sockets::class))
            ->setArgument('$webSocketServer', new Reference(WebSocketServer::class))
            ->setArgument('$settings', new Reference(WebSocketSettings::class))
            ->setArgument('$table', new Reference(ConnectionTable::class))
            ->setArgument('$metrics', new Reference(WebSocketMetrics::class))
            ->addTag('swoole_bundle.server_configurator');

        $container->register(WebSocketWorkerStartHandler::class)
            ->setPublic(false)
            ->setArgument('$webSocketServer', new Reference(WebSocketServer::class))
            ->setArgument('$decorated', new Reference(WebSocketWorkerStartHandler::class . '.inner'))
            ->setDecoratedService(WorkerStartHandler::class);

        // Outermost of the worker exit handlers: the connections are closed and their handlers' onClose() started
        // before the service pools are drained of what nobody holds.
        $container->register(WebSocketWorkerExitHandler::class)
            ->setPublic(false)
            ->setArgument('$webSocketServer', new Reference(WebSocketServer::class))
            ->setArgument('$decorated', new Reference(WebSocketWorkerExitHandler::class . '.inner'))
            ->setDecoratedService(WorkerExitHandler::class, null, -100);

        $container->register(WebSocketWorkerStopHandler::class)
            ->setPublic(false)
            ->setArgument('$webSocketServer', new Reference(WebSocketServer::class))
            ->setArgument('$decorated', new Reference(WebSocketWorkerStopHandler::class . '.inner'))
            ->setDecoratedService(WorkerStopHandler::class);

        // The kernel's side of the handshake: the route of every path, its controller, and the hook that tells
        // the server an upgrade response went out.
        $container->register(WebSocketUpgradeController::class)
            ->setPublic(true)
            ->setArgument('$handshakes', new Reference(Handshakes::class))
            ->setArgument(
                '$tokenStorage',
                new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            )
            ->setArgument('$subprotocols', $settings['subprotocols'])
            ->addTag('controller.service_arguments');

        $container->register(WebSocketUpgradeResponseProcessor::class)
            ->setPublic(false)
            ->setArgument('$decorated', new Reference(WebSocketUpgradeResponseProcessor::class . '.inner'))
            ->setArgument('$handshakes', new Reference(Handshakes::class))
            ->setDecoratedService(ResponseProcessor::class, null, -1000);

        $container->register(WebSocketRouteLoader::class)
            ->setPublic(false)
            ->setArgument('$decorated', new Reference(WebSocketRouteLoader::class . '.inner'))
            ->setArgument('$paths', '%' . ContainerConstants::PARAM_WEBSOCKET_PATHS . '%')
            ->setDecoratedService('routing.loader', null, -100);

        $container->register(WebSocketMetricsApi::class)
            ->setPublic(false)
            ->setArgument('$decorated', new Reference(WebSocketMetricsApi::class . '.inner'))
            ->setArgument('$metrics', new Reference(WebSocketMetrics::class))
            ->setDecoratedService(Api::class);
    }

    /**
     * @param HmrConfig $hmr
     */
    private function configureHttpServerHMR(array $hmr, ContainerBuilder $container): void
    {
        if ($hmr['enabled'] === 'off' || !$this->isDebug($container)) {
            return;
        }

        if ($hmr['enabled'] === 'external') {
            $container->register(NonReloadableFiles::class)
                ->addTag('swoole_bundle.bootable_service')
                ->setArgument('$kernelCacheDir', $container->getParameter('kernel.cache_dir'))
                ->setArgument('$filePathDir', $hmr['file_path'] ?? $container->getParameter('swoole_bundle.cache_dir'))
                ->setArgument('$fileSystem', new Reference(Filesystem::class));

            return;
        }

        // The reloader itself, under its own id: what HotModuleReloader resolves to is the wrapper
        // below, so that everything asking for one gets the container check in front of it.
        if ($hmr['enabled'] === 'inotify') {
            $container->register(InotifyHMR::class)
                ->addTag('swoole_bundle.bootable_service');
            $watcher = InotifyHMR::class;
        }

        if ($hmr['enabled'] === 'stat') {
            $container->register(StatHMR::class)
                ->addTag('swoole_bundle.bootable_service')
                ->setArgument('$kernelCacheDir', $container->getParameter('kernel.cache_dir'));
            $watcher = StatHMR::class;
        }

        if (!isset($watcher)) {
            return;
        }

        // Booted in the master, which is the only place its answer is right - it has to be the set of
        // files loaded before the fork.
        $container->register(NonReloadableCodeFreshness::class)
            ->setPublic(false)
            ->setAutoconfigured(false)
            ->addTag('swoole_bundle.bootable_service')
            ->setArgument('$kernelCacheDir', $container->getParameter('kernel.cache_dir'));

        $container->register(HotModuleReloader::class, RestartAwareHotModuleReloader::class)
            ->setPublic(false)
            ->setAutoconfigured(false)
            ->setArgument('$decorated', new Reference($watcher))
            ->setArgument('$conditions', [
                // The container first: a config change is the one a developer is most likely to be
                // waiting on, and naming it beats naming whichever file happened to be checked first.
                new Reference(ContainerFreshness::class),
                new Reference(NonReloadableCodeFreshness::class),
            ])
            ->setArgument('$logger', new Reference('logger'))
            ->addTag('monolog.logger', [
                'channel' => 'swoole',
            ]);

        $container->register(HotModuleReloadTimer::class)
            ->setPublic(false)
            ->setAutoconfigured(false)
            ->setArgument('$swoole', new Reference(Swoole::class));

        $container->register(HMRWorkerStartHandler::class)
            ->setPublic(false)
            ->setAutoconfigured(false)
            ->setArgument('$hmr', new Reference(HotModuleReloader::class))
            ->setArgument('$timer', new Reference(HotModuleReloadTimer::class))
            ->setArgument('$decorated', new Reference(HMRWorkerStartHandler::class . '.inner'))
            ->setDecoratedService(WorkerStartHandler::class);

        // Registered with the timer and not just alongside it: the worker that started the timer is the
        // one that has to stop it, and it has to do so from onWorkerExit or not at all.
        $container->register(HMRWorkerExitHandler::class)
            ->setPublic(false)
            ->setAutoconfigured(false)
            ->setArgument('$timer', new Reference(HotModuleReloadTimer::class))
            ->setArgument('$decorated', new Reference(HMRWorkerExitHandler::class . '.inner'))
            ->setDecoratedService(WorkerExitHandler::class);
    }

    /**
     * @return 'inotify'|'stat'
     */
    private function resolveAutoHMR(): string
    {
        return extension_loaded('inotify') ? 'inotify' : 'stat';
    }

    /**
     * Registers optional http server dependencies providing various features.
     *
     * @param ServicesConfig $config
     */
    private function configureHttpServerServices(array $config, ContainerBuilder $container): void
    {
        // RequestFactoryInterface
        // -----------------------
        if ($config['cloudfront_proto_header_handler']) {
            $container->register(CloudFrontRequestFactory::class)
                ->addArgument(new Reference(CloudFrontRequestFactory::class . '.inner'))
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setDecoratedService(RequestFactory::class, null, -10);
        }

        // RequestHandlerInterface
        // -------------------------
        if ($config['trust_all_proxies_handler']) {
            $container->register(TrustAllProxiesRequestHandler::class)
                ->addArgument(new Reference(TrustAllProxiesRequestHandler::class . '.inner'))
                ->addTag('swoole_bundle.bootable_service')
                ->setDecoratedService(RequestHandler::class, null, -10);
        }

        if ($config['blackfire_profiler']) {
            $container->register(ProbeFactory::class)
                ->setClass(ExtensionProbeFactory::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false);

            $container->register(BlackfireProfilerInterface::class)
                ->setClass(BlackfireProfiler::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$probeFactory', new Reference(ProbeFactory::class));

            $container->register(WithProfiler::class)
                ->setClass(WithProfiler::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$middlewareInjector', new Reference(MiddlewareInjector::class))
                ->setArgument('$profiler', new Reference(BlackfireProfilerInterface::class));
            $def = $container->getDefinition('swoole_bundle.server.http_server.configurator.for_server_run_command');
            $def->addArgument(new Reference(WithProfiler::class));
            $def = $container->getDefinition('swoole_bundle.server.http_server.configurator.for_server_start_command');
            $def->addArgument(new Reference(WithProfiler::class));
        }

        if ($config['blackfire_monitoring'] && InstalledVersions::isInstalled('blackfire/php-sdk')) {
            $container->setParameter(ContainerConstants::PARAM_BLACKFIRE_MONITORING_ENABLED, true);
        }

        if ($config['tideways_apm']['enabled'] && class_exists(TidewaysProfiler::class)) {
            $container->register(RequestDataProvider::class)
                ->setClass(RequestDataProvider::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$requestFactory', new Reference(RequestFactory::class));

            $container->register(RequestProfiler::class)
                ->setClass(RequestProfiler::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$dataProvider', new Reference(RequestDataProvider::class))
                ->setArgument('$serviceName', $config['tideways_apm']['service_name']);

            $container->register(TidewaysMiddlewareFactory::class)
                ->setClass(TidewaysMiddlewareFactory::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$profiler', new Reference(RequestProfiler::class));

            $container->register(Apm::class)
                ->setClass(Apm::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$injector', new Reference(MiddlewareInjector::class))
                ->setArgument('$middlewareFactory', new Reference(TidewaysMiddlewareFactory::class));

            $container->register(WithApm::class)
                ->setClass(WithApm::class)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setPublic(false)
                ->setArgument('$apm', new Reference(Apm::class));
            $def = $container->getDefinition('swoole_bundle.server.http_server.configurator.for_server_run_command');
            $def->addArgument(new Reference(WithApm::class));
            $def = $container->getDefinition('swoole_bundle.server.http_server.configurator.for_server_start_command');
            $def->addArgument(new Reference(WithApm::class));
        }

        if (!$config['access_log']['enabled']) {
            return;
        }

        $accessLogFormatter = $container->register(AccessLogFormatter::class)
            ->setClass(SimpleAccessLogFormatter::class)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setPublic(false);

        if ($config['access_log']['format'] !== null) {
            $accessLogFormatter->setArgument('$format', $config['access_log']['format']);
        }

        $container->register(AccessLogOnKernelTerminate::class)
            ->setClass(AccessLogOnKernelTerminate::class)
            ->addTag('kernel.event_subscriber')
            ->addTag('monolog.logger', ['channel' => 'swoole.access_log'])
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setPublic(false)
            ->setArgument('$formatter', new Reference(AccessLogFormatter::class));

        if (!$config['access_log']['register_monolog_formatter_service']) {
            return;
        }

        $lineFormatterServiceName = 'monolog.formatter.line.swoole.access_log';
        if (isset($config['access_log']['monolog_formatter_service_name'])) {
            $lineFormatterServiceName = $config['access_log']['monolog_formatter_service_name'];
        }
        $lineFormatterFormat = "%%message%% %%context%% %%extra%%\n";
        if (isset($config['access_log']['monolog_formatter_format'])) {
            $lineFormatterFormat = $config['access_log']['monolog_formatter_format'];
        }
        $container->register($lineFormatterServiceName)
            ->setClass(LineFormatter::class)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setPublic(false)
            ->setArgument('$format', $lineFormatterFormat);
    }

    private function configureSymfonyExceptionHandler(ContainerBuilder $container): void
    {
        $this->registerSymfonyErrorHandler($container, 'To be able to use Symfony exception handler');
        $container->register(ThrowableHandlerFactory::class)
            ->setPublic(false);
        $container->register('swoole_bundle.error_handler.symfony_kernel_throwable_handler', ReflectionMethod::class)
            ->setFactory([ThrowableHandlerFactory::class, 'newThrowableHandler'])
            ->setPublic(false);
        $container->register(ExceptionHandlerFactory::class)
            ->setArgument('$kernel', new Reference('http_kernel')) // @todo check if this is ok with coroutines enabled
            ->setArgument(
                '$throwableHandler',
                new Reference('swoole_bundle.error_handler.symfony_kernel_throwable_handler')
            )
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setPublic(false);
        $container->register(ErrorResponder::class)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setPublic(false)
            ->setArgument('$errorHandler', new Reference('swoole_bundle.error_handler.symfony_error_handler'))
            ->setArgument('$handlerFactory', new Reference(ExceptionHandlerFactory::class));
        $container->register(SymfonyExceptionHandler::class)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setPublic(false)
            ->setArgument('$kernel', new Reference('http_kernel')) // @todo check if this is ok with coroutines enabled
            ->setArgument('$requestFactory', new Reference(RequestFactory::class))
            ->setArgument('$responseProcessor', new Reference(ResponseProcessor::class))
            ->setArgument('$errorResponder', new Reference(ErrorResponder::class));
    }

    /**
     * The Symfony error handler both the `symfony` exception handler and coroutines run on.
     *
     * With coroutines on, SwooleBundle::boot() installs it as the process's exception and error handler, so that
     * every coroutine gets a handler of its own - whatever exception handler type the server answers errors with.
     * It used to be registered by the `symfony` type alone, and a server with coroutines and any other type could
     * not boot: "You have requested a non-existent service swoole_bundle.error_handler.symfony_error_handler".
     */
    private function registerSymfonyErrorHandler(ContainerBuilder $container, string $neededFor): void
    {
        if ($container->hasDefinition('swoole_bundle.error_handler.symfony_error_handler')) {
            return;
        }

        if (!class_exists(ErrorHandler::class)) {
            throw new RuntimeException($neededFor . ', the "symfony/error-handler" package needs to be installed.');
        }

        $container->register('swoole_bundle.error_handler.resetter', ErrorHandlerResetter::class)
            ->setPublic(false);
        $container->register('swoole_bundle.error_handler.symfony_error_handler', ErrorHandler::class)
            ->setPublic(true)
            // the handler is pooled per coroutine, but ErrorHandler::handleException() leaves a
            // `[$this, 'renderException']` behind in $exceptionHandler which makes the next request's
            // proxied setExceptionHandler() call fatal - see ErrorHandlerResetter
            ->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, [
                'resetter' => 'swoole_bundle.error_handler.resetter',
            ]);
    }

    /**
     * @param TaskWorkerConfig $config
     * @param int|string $workerMaxRequest the http workers' setting; a string while it is an env placeholder
     * @return SwooleSettings
     */
    private function configureTaskWorker(
        array $config,
        int|string $workerMaxRequest,
        ContainerBuilder $container,
    ): array {
        $commandGroups = array_values($config['commands'] ?? []);
        $workerCount = $config['settings']['worker_count'] ?? null;
        $coroutinesEnabled = (bool) $container->getParameter(ContainerConstants::PARAM_COROUTINES_ENABLED);

        if ($commandGroups !== []) {
            // Commands imply the workers to run them on, so a worker_count left unset is filled in
            // rather than treated as "no task workers wanted" - which is what the check below would
            // otherwise make of it, silently dropping every configured command.
            $workerCount = $this->configureTaskWorkerCommands(
                $commandGroups,
                $workerCount,
                $coroutinesEnabled,
                $workerMaxRequest,
                $container,
            );
        }

        if ($workerCount === null) {
            return [];
        }

        $settings = [];
        $settings['task_worker_count'] = $workerCount;
        $settings['task_use_object'] = true;
        $this->configureTaskWorkerServices($config['services'], $container);

        if ($coroutinesEnabled) {
            $settings['task_enable_coroutine'] = true;
        }

        return $settings;
    }

    /**
     * EXPERIMENTAL. Registers the long running console command machinery.
     *
     * @param list<list<string>> $commandGroups one group per task worker
     * @param int|string|null $workerCount a string while it is auto or an env placeholder
     * @return int|string the task worker count: the one configured, else the number of groups
     * @see docs/swoole-task-worker-commands.md
     */
    private function configureTaskWorkerCommands(
        array $commandGroups,
        int|string|null $workerCount,
        bool $coroutinesEnabled,
        int|string $workerMaxRequest,
        ContainerBuilder $container,
    ): int|string {
        $this->assertCommandGroupsRunnable($commandGroups, $coroutinesEnabled);

        if (!$coroutinesEnabled) {
            $this->assertNoMaxRequestForBlockingCommands($workerMaxRequest);

            // The same check again before the server starts, for the value the line above could not see:
            // an env placeholder is only a number once the server runs.
            $container->register(RefuseMaxRequestWithBlockingCommands::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$configuration', new Reference(HttpServerConfiguration::class))
                ->addTag('swoole_bundle.server_configurator');
        }

        $required = count($commandGroups);
        $workerCount ??= $required;

        if (is_string($workerCount) && ctype_digit($workerCount)) {
            $workerCount = (int) $workerCount;
        }

        if (is_int($workerCount) && $workerCount < $required) {
            throw TooFewTaskWorkersForCommands::forGroups($required, $workerCount);
        }

        if (is_string($workerCount)) {
            // auto, or an env placeholder: a number only once the server runs, so it is checked then
            $container->register(RefuseTooFewTaskWorkersForCommands::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$configuration', new Reference(HttpServerConfiguration::class))
                ->setArgument('$commandGroups', $required)
                ->addTag('swoole_bundle.server_configurator');
        }

        $container->register(WorkerStopSignal::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false);

        $container->register(WorkerRetirement::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false);

        // Registered with the rest of the task worker services and nowhere else, so an application
        // configuring no commands has no flag, no shared memory and a server:run that can only ever
        // exit the way it always did. The commands take it nullOnInvalid for exactly that.
        //
        // What makes the Atomic inside it shared is that the server command holds it: the command is
        // built, and so the flag allocated, in the process that then calls start() and forks the
        // workers, which inherit it. A worker that built one of its own would have a flag nobody else
        // can see - TaskWorkerCommandsUnrunnableTest is what would notice, since the exit code it
        // asserts is read in that first process.
        $container->register(TaskWorkerFailure::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false);

        $container->register(WithWorkerStopSignal::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$stopSignal', new Reference(WorkerStopSignal::class))
            ->addTag('swoole_bundle.server_configurator');

        // Who raises the stop flag depends on the mode, because it depends on who can hear the server stop.
        // With coroutines on, the task worker is back in its event loop while its commands run and raises
        // for itself - and http workers must not, since one recycled by worker_max_request leaves through
        // the same callbacks. With coroutines off the task worker is blocked in its command and hears
        // nothing, so an http worker is the only one that can.
        $container->register(
            $coroutinesEnabled ? RaiseStopSignalOnTaskWorkerExit::class : RaiseStopSignalOnWorkerShutdown::class,
        )
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$stopSignal', new Reference(WorkerStopSignal::class))
            ->setArgument('$retirement', new Reference(WorkerRetirement::class))
            ->addTag('kernel.event_subscriber');

        // Caught here rather than when a worker tries to resolve its first command line: without
        // framework-bundle there is no console Application to run anything through, and a container
        // that compiles only to fail in every task worker is worse than one that refuses to compile.
        if (!class_exists(Application::class)) {
            throw CommandNotRunnable::consoleUnavailable();
        }

        // Shared, one per worker. Not pooled: an Application per coroutine would have each of them
        // reach the command loader, and ServiceLocatorTrait::get() reads its re-entry guard as a
        // circular reference when a second coroutine arrives while the first is suspended in the
        // factory. Shared keeps that path single-file - only the first resolve consults the loader,
        // every later one finds the command memoized.
        $container->register(TaskWorkerCommands::APPLICATION_SERVICE_ID, Application::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$kernel', new Reference('kernel'))
            // The worker owns the process lifetime, not the command: a command that finished is a
            // worker to be recycled, decided by CommandGroupRunner, and never a process that exits
            // from under swoole.
            ->addMethodCall('setAutoExit', [false])
            // Failures have to come back as throwables so they can be logged with the command they
            // came from and counted as a crashed worker, rather than rendered to stdout and swallowed.
            ->addMethodCall('setCatchExceptions', [false])
            ->addMethodCall('setDispatcher', [new Reference('event_dispatcher')]);

        $container->register(ApplicationCommandResolver::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$application', new Reference(TaskWorkerCommands::APPLICATION_SERVICE_ID));

        $container->register(StreamCommandOutputFactory::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false);

        $container->register(CommandGroupRunner::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$resolver', new Reference(ApplicationCommandResolver::class))
            ->setArgument('$outputFactory', new Reference(StreamCommandOutputFactory::class))
            ->setArgument('$stopSignal', new Reference(WorkerStopSignal::class))
            ->setArgument('$retirement', new Reference(WorkerRetirement::class))
            ->setArgument('$runningCommand', new Reference(RunningCommand::class))
            ->setArgument('$swoole', new Reference(Swoole::class))
            ->setArgument('$failure', new Reference(TaskWorkerFailure::class))
            ->setArgument('$logger', new Reference('logger'))
            ->setArgument('$servicePools', new Reference(ServicePoolContainer::class))
            ->setArgument('$stopCheck', new Reference(StopCheck::class))
            ->addTag('monolog.logger', [
                'channel' => 'swoole',
            ]);

        $container->register(TaskWorkerCommands::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$groups', $commandGroups);

        $container->register(LongRunningCommandsWorkerStartHandler::class)
            ->setPublic(false)
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$commands', new Reference(TaskWorkerCommands::class))
            ->setArgument('$runner', new Reference(CommandGroupRunner::class))
            ->setArgument('$stopSignal', new Reference(WorkerStopSignal::class))
            ->setArgument('$coroutinesEnabled', $coroutinesEnabled)
            ->setArgument('$decorated', new Reference(LongRunningCommandsWorkerStartHandler::class . '.inner'))
            // Lower priority than HMR's decorator puts this one outermost, so the handlers it wraps have
            // all run by the time a blocking command takes the process over and never returns.
            ->setDecoratedService(WorkerStartHandler::class, null, -10);

        if (class_exists(WorkerRunningEvent::class)) {
            $container->register(StopMessengerWorkerOnShutdown::class)
                ->setPublic(false)
                ->setAutowired(false)
                ->setAutoconfigured(false)
                ->setArgument('$stopCheck', new Reference(StopCheck::class))
                ->addTag('kernel.event_subscriber');
        }

        return $workerCount;
    }

    /**
     * Only a number can be checked here. An env placeholder is a string until the server runs, and is
     * left to RefuseMaxRequestWithBlockingCommands, which sees the resolved value.
     *
     * @throws WorkerMaxRequestUnsupported
     */
    private function assertNoMaxRequestForBlockingCommands(int|string $workerMaxRequest): void
    {
        if (is_string($workerMaxRequest) && !ctype_digit($workerMaxRequest)) {
            return;
        }

        if ((int) $workerMaxRequest <= 0) {
            return;
        }

        throw WorkerMaxRequestUnsupported::forBlockingCommands((int) $workerMaxRequest);
    }

    /**
     * @param list<list<string>> $commandGroups
     */
    private function assertCommandGroupsRunnable(array $commandGroups, bool $coroutinesEnabled): void
    {
        foreach ($commandGroups as $index => $group) {
            if ($group === []) {
                throw new InvalidConfigurationException(sprintf(
                    'swoole.task_worker.commands group #%d is empty. Every group must name at least one '
                    . 'command, since a group is what claims a task worker.',
                    $index,
                ));
            }

            if ($coroutinesEnabled || count($group) === 1) {
                continue;
            }

            // Without coroutines there is no scheduler to spawn into: the one command blocks
            // onWorkerStart and owns the process, so a second command in the same group could never
            // start. Rejecting it here beats a task worker that silently runs only its first command.
            throw new InvalidConfigurationException(sprintf(
                'swoole.task_worker.commands group #%d lists %d commands to share one task worker, '
                . 'which needs platform.coroutines.enabled to be true. With coroutines off a task '
                . 'worker can run a single command; split them into %d separate groups instead.',
                $index,
                count($group),
                count($group),
            ));
        }
    }

    /**
     * @param TaskWorkerServicesConfig $config
     */
    private function configureTaskWorkerServices(array $config, ContainerBuilder $container): void
    {
        $loggingHandler = $container->findDefinition(ExceptionLoggingTransportHandler::class);
        $loggingHandler->setArgument(
            '$decorated',
            new Reference(ExceptionLoggingTransportHandler::class . '.inner')
        );
        $loggingHandler->setDecoratedService(TaskHandler::class, null, -9998);

        if (!$config['reset_handler']) {
            return;
        }

        $resetHandler = $container->findDefinition(ServiceResettingTransportHandler::class);
        $resetHandler->setArgument(
            '$decorated',
            new Reference(ServiceResettingTransportHandler::class . '.inner')
        );
        $resetHandler->setDecoratedService(TaskHandler::class, null, -9997);
    }

    /**
     * @param SwooleSettings $swooleSettings
     */
    private function assignSwooleConfiguration(
        array $swooleSettings,
        string $runningMode,
        ?int $maxConcurrency,
        string $fiberContext,
        ContainerBuilder $container,
    ): void {
        $container->getDefinition(HttpServerConfiguration::class)
            ->addArgument(new Reference(Swoole::class))
            ->addArgument(new Reference(Sockets::class))
            ->addArgument($runningMode)
            ->addArgument($swooleSettings)
            ->addArgument($maxConcurrency)
            ->addArgument($fiberContext);
    }

    /**
     * @param array<never, never>|SessionConfig $config
     */
    private function configureSession(array $config, ContainerBuilder $container): void
    {
        $container->setParameter('swoole_bundle.session.max_data_bytes', $config['max_data_bytes'] ?? 4096);
        $container->setParameter('swoole_bundle.session.max_active_sessions', $config['max_active_sessions'] ?? 1024);
    }

    private function isProd(ContainerBuilder $container): bool
    {
        return $container->getParameter('kernel.environment') === 'prod';
    }

    private function isDebug(ContainerBuilder $container): bool
    {
        return (bool) $container->getParameter('kernel.debug');
    }

    private function isDebugOrNotProd(ContainerBuilder $container): bool
    {
        return $this->isDebug($container) || !$this->isProd($container);
    }
}
