<?php

declare(strict_types=1);

use SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->defaults()
        ->autowire()
        ->autoconfigure();

    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'services' => [
                'access_log' => [
                    'enabled' => true,
                    'format' => '%A ' . SimpleAccessLogFormatter::FORMAT_COMMON,
                ],
            ],
        ],
    ]);
};
