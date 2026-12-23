<?php

/**
 * EXPERIMENTAL feature - one messenger consumer handling many messages at once, each in a coroutine of its own.
 *
 * The other shape of task_worker_messenger: there four consumers handle a message each, here one handles twenty.
 */

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('swoole', [
        'http_server' => [
            // Nothing routes to it; it is here to hold the server up while the task worker works.
            'settings' => [
                'worker_count' => 1,
                'worker_max_wait_time' => 10,
            ],
            'hmr' => [
                'enabled' => 'off',
            ],
        ],
        'task_worker' => [
            'commands' => [
                'messenger:consume default --concurrency=20 --sleep=0.1 --memory-limit=512M',
            ],
        ],
        'platform' => [
            'coroutines' => [
                'enabled' => true,
                // One for each message and one for the consumer, which fetches and acknowledges on its own.
                'max_service_instances' => 21,
                'doctrine_processor_config' => [
                    'limits' => [
                        'default' => 21,
                    ],
                ],
            ],
        ],
    ]);
};
