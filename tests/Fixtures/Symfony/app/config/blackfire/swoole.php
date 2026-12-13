<?php

declare(strict_types=1);

use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ProbeFactory;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbeFactory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('swoole', [
        'http_server' => [
            'services' => [
                'blackfire_profiler' => true,
            ],
        ],
    ]);

    // Profiling for real needs the Blackfire extension and an agent with credentials. The fake probe
    // answers like one, so the server can be seen profiling a request from start to finish.
    $containerConfigurator->services()
        ->set(ProbeFactory::class, FakeProbeFactory::class);
};
