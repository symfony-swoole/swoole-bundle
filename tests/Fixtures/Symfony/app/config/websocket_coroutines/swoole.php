<?php

declare(strict_types=1);

use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\ShouldBeProxified2;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket\PooledServiceHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // The websocket environment with coroutines: every handler callback runs in a coroutine of its own, and the
    // pooled services it used are given back when it ends.
    $containerConfigurator->import(__DIR__ . '/../websocket/swoole.php');

    $parameters = $containerConfigurator->parameters();

    $parameters->set('env(WORKER_COUNT)', 1);
    $parameters->set('env(REACTOR_COUNT)', 1);

    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'exception_handler' => [
                'type' => 'symfony',
            ],
        ],
        'platform' => [
            'coroutines' => [
                'enabled' => true,
                'max_concurrency' => 30,
                'max_service_instances' => 20,
            ],
        ],
    ]);

    $services = $containerConfigurator->services();

    $services->defaults()
        ->autowire()
        ->autoconfigure();

    $services->set(ShouldBeProxified2::class)
        ->tag('swoole_bundle.stateful_service', [
            'limit' => 10,
        ]);

    $services->set(PooledServiceHandler::class)
        ->tag('swoole_bundle.websocket_handler', ['path' => '/ws/pooled']);
};
