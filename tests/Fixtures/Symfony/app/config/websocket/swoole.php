<?php

declare(strict_types=1);

use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket\ConcurrentHandler;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket\EchoHandler;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket\EventJournal;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // A WebSocket port beside the HTTP server, in process mode and without coroutines. The other websocket_*
    // environments import this file and change what they are about.
    $parameters = $containerConfigurator->parameters();

    $parameters->set('env(WEBSOCKET_PORT)', 9502);
    $parameters->set('env(WEBSOCKET_IDLE_TIMEOUT)', 60);
    $parameters->set('env(WEBSOCKET_PING_INTERVAL)', 25);

    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'api' => true,
            // A reload closes every WebSocket connection, so nothing but the tests themselves may cause one here.
            'hmr' => [
                'enabled' => 'off',
            ],
            'services' => [
                'access_log' => [
                    'enabled' => true,
                ],
            ],
            'websocket' => [
                'enabled' => true,
                'host' => '0.0.0.0',
                'port' => '%env(int:WEBSOCKET_PORT)%',
                'handlers' => [
                    '/ws/concurrent' => [
                        'service' => ConcurrentHandler::class,
                        'concurrent' => true,
                    ],
                ],
                'settings' => [
                    'max_frame_size' => 65536,
                    'ping_interval' => '%env(int:WEBSOCKET_PING_INTERVAL)%',
                    'idle_timeout' => '%env(int:WEBSOCKET_IDLE_TIMEOUT)%',
                    'subprotocols' => ['v2.test', 'v1.test'],
                    'buffer_high_watermark' => 1048576,
                    'buffer_low_watermark' => 65536,
                ],
            ],
        ],
    ]);

    $services = $containerConfigurator->services();

    $services->defaults()
        ->autowire()
        ->autoconfigure();

    $services->set(EventJournal::class)
        ->arg('$file', '%test.var_dir%/websocket-events.log');

    // Registered here and not with the rest of the TestBundle: they ask for services only a server with a
    // WebSocket port has.
    $services->set(EchoHandler::class);
    $services->set(ConcurrentHandler::class);
};
