<?php

declare(strict_types=1);

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerProfileCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerReloadCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerRestartCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerRunCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerStartCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerStatusCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerStopCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerWatchCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServicePoolsDebugCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\TaskWorkerFailure;
use SwooleBundle\SwooleBundle\Metrics\MetricsProvider;
use SwooleBundle\SwooleBundle\Server\Api\ApiServerClientFactory;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\Configurator\CallableChainConfigurator;
use SwooleBundle\SwooleBundle\Server\Configurator\CallableChainConfiguratorFactory;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServerFactory;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use SwooleBundle\SwooleBundle\Server\Runtime\HMR\ContainerFreshness;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->defaults();

    $services->set(ServicePoolsDebugCommand::class)
        ->arg('$container', service('service_container'))
        ->tag('console.command', [
            'command' => 'swoole:debug:service-pools',
        ]);

    $services->set(ServerStatusCommand::class)
        ->arg('$sockets', service(Sockets::class))
        ->arg('$apiServerClientFactory', service(ApiServerClientFactory::class))
        ->arg('$metricsProvider', service(MetricsProvider::class))
        ->arg('$parameterBag', service('parameter_bag'))
        ->tag('console.command', [
            'command' => 'swoole:server:status',
        ]);

    $services->set(ServerStopCommand::class)
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class))
        ->arg('$parameterBag', service('parameter_bag'))
        ->tag('console.command', [
            'command' => 'swoole:server:stop',
        ]);

    $services->set(ServerReloadCommand::class)
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class))
        ->arg('$parameterBag', service('parameter_bag'))
        ->tag('console.command', [
            'command' => 'swoole:server:reload',
        ]);

    $services->set(ServerWatchCommand::class)
        ->arg('$projectDir', '%kernel.project_dir%')
        ->arg('$kernelEnvironment', '%kernel.environment%')
        ->arg('$kernelDebug', '%kernel.debug%')
        ->arg('$cacheDir', '%kernel.cache_dir%')
        ->arg('$freshness', service(ContainerFreshness::class))
        ->arg('$filesystem', service('swoole_bundle.filesystem'))
        ->tag('console.command', [
            'command' => 'swoole:server:watch',
        ]);

    $services->set(
        'swoole_bundle.server.http_server.configurator.for_server_start_command',
        CallableChainConfigurator::class
    )
        ->factory([
            service(CallableChainConfiguratorFactory::class),
            'make',
        ])
        ->args([
            service('swoole_bundle.server.http_server.configurator_collection'),
            service('swoole_bundle.server.http_server.configurator.with_request_handler'),
        ]);

    // No $taskWorkerFailure here on purpose: this command daemonizes, so the process that could return
    // an exit code has already gone by the time the server stops, and nobody is left to read it. The
    // foreground commands below are where it means something.
    $services->set(ServerStartCommand::class)
        ->arg('$httpServerFactory', service(HttpServerFactory::class))
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class))
        ->arg('$serverConfigurator', service('swoole_bundle.server.http_server.configurator.for_server_start_command'))
        ->arg('$parameterBag', service('parameter_bag'))
        ->arg('$bootManager', service(Bootable::class))
        ->tag('console.command', [
            'command' => 'swoole:server:start',
        ]);

    // Daemonizes like swoole:server:start, so no $taskWorkerFailure either.
    $services->set(ServerRestartCommand::class)
        ->arg('$httpServerFactory', service(HttpServerFactory::class))
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class))
        ->arg('$serverConfigurator', service('swoole_bundle.server.http_server.configurator.for_server_start_command'))
        ->arg('$parameterBag', service('parameter_bag'))
        ->arg('$bootManager', service(Bootable::class))
        ->tag('console.command', [
            'command' => 'swoole:server:restart',
        ]);

    $services->set(
        'swoole_bundle.server.http_server.configurator.for_server_run_command',
        CallableChainConfigurator::class
    )
        ->factory([
            service(CallableChainConfiguratorFactory::class),
            'make',
        ])
        ->args([
            service('swoole_bundle.server.http_server.configurator_collection'),
            service('swoole_bundle.server.http_server.configurator.with_request_handler'),
            service('swoole_bundle.server.http_server.configurator.default_handler'),
        ]);

    $services->set(ServerRunCommand::class)
        ->arg('$httpServerFactory', service(HttpServerFactory::class))
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class))
        ->arg('$serverConfigurator', service('swoole_bundle.server.http_server.configurator.for_server_run_command'))
        ->arg('$parameterBag', service('parameter_bag'))
        ->arg('$bootManager', service(Bootable::class))
        ->arg('$taskWorkerFailure', service(TaskWorkerFailure::class)->nullOnInvalid())
        ->tag('console.command', [
            'command' => 'swoole:server:run',
        ]);

    $services->set(
        'swoole_bundle.server.http_server.configurator.for_server_profile_command',
        CallableChainConfigurator::class
    )
        ->factory([
            service(CallableChainConfiguratorFactory::class),
            'make',
        ])
        ->args([
            service('swoole_bundle.server.http_server.configurator_collection'),
            service('swoole_bundle.server.http_server.configurator.with_limited_request_handler'),
            service('swoole_bundle.server.http_server.configurator.default_handler'),
        ]);

    $services->set(ServerProfileCommand::class)
        ->arg('$httpServerFactory', service(HttpServerFactory::class))
        ->arg('$server', service(HttpServer::class))
        ->arg('$serverConfiguration', service(HttpServerConfiguration::class))
        ->arg(
            '$serverConfigurator',
            service('swoole_bundle.server.http_server.configurator.for_server_profile_command')
        )
        ->arg('$parameterBag', service('parameter_bag'))
        ->arg('$bootManager', service(Bootable::class))
        ->arg('$taskWorkerFailure', service(TaskWorkerFailure::class)->nullOnInvalid())
        ->tag('console.command', [
            'command' => 'swoole:server:profile',
        ]);
};
