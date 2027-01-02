<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // The websocket environment in reactor mode, where each worker holds its own connections.
    $containerConfigurator->import(__DIR__ . '/../websocket/swoole.php');

    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'running_mode' => 'reactor',
        ],
    ]);
};
