<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareFactory;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareInjector;

/**
 * Puts the profiler in front of the server's request handler.
 */
final readonly class WithProfiler implements Configurator, MiddlewareFactory
{
    public function __construct(
        private MiddlewareInjector $middlewareInjector,
        private Profiler $profiler,
    ) {}

    public function configure(Server $server): void
    {
        $this->middlewareInjector->injectMiddleware($server, $this);
    }

    public function createMiddleware(callable $nextMiddleware): callable
    {
        return new ProfilingMiddleware($nextMiddleware, $this->profiler);
    }
}
