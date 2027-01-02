<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // One worker is what a server measured for coverage gets, whatever its environment asks for: this file is
    // loaded after the environment's own. A test that is about several workers asks for them here.
    $containerConfigurator->parameters()
        ->set('env(COVERAGE_WORKER_COUNT)', 1);

    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'settings' => [
                'worker_count' => '%env(int:COVERAGE_WORKER_COUNT)%',
                'reactor_count' => 1,
            ],
        ],
    ]);
};
