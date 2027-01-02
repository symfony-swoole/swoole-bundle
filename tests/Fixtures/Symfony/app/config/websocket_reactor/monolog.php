<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('monolog', [
        'handlers' => [
            'access_log' => [
                'type' => 'stream',
                'path' => '%test.var_dir%/websocket-access.log',
                'level' => 'info',
                'channels' => ['swoole.access_log'],
            ],
        ],
    ]);
};
