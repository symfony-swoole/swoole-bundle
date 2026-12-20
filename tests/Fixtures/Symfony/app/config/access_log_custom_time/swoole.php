<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->import('../access_log/monolog.php');
    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'services' => [
                'access_log' => [
                    'enabled' => true,
                    'format' => '%%{%%H:%%M:%%S}t "%%r"',
                ],
            ],
        ],
    ]);
};
