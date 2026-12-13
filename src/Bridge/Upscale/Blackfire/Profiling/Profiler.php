<?php

/**
 * Copied from upscale/swoole-blackfire 4.3.0 (https://github.com/upscalesoftware/swoole-blackfire) and changed
 * to the bundle's code style, with the probe made by a ProbeFactory and the server instrumented by the bundle's
 * MiddlewareInjector. Copyright © Upscale Software. Licensed under the Apache License 2.0
 * (https://www.apache.org/licenses/LICENSE-2.0).
 */

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareFactory;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareInjector;
use UnexpectedValueException;

/**
 * Not final: an application can extend it to decide differently when a profile starts and stops.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class Profiler implements MiddlewareFactory
{
    private Probe|null $probe = null;

    private Request|null $request = null;

    public function __construct(
        private readonly ProbeFactory $probeFactory = new ExtensionProbeFactory(),
        private readonly MiddlewareInjector $middlewareInjector = new MiddlewareInjector(),
    ) {}

    /**
     * Install profiler instrumentation.
     */
    public function instrument(Server $server): void
    {
        $this->middlewareInjector->injectMiddleware($server, $this);
    }

    /**
     * Invoke a given middleware decorated for profiling.
     */
    public function inspect(Request $request, Response $response, callable $middleware): void
    {
        $middleware = $this->createMiddleware($middleware);
        $middleware($request, $response);
    }

    /**
     * Start profiling a given request.
     */
    public function start(Request $request): bool
    {
        if ($this->probe !== null || !isset($request->header['x-blackfire-query'])) {
            return false;
        }

        $probe = $this->probeFactory->createProbe($request->header['x-blackfire-query']);

        if ($probe === null) {
            return false;
        }

        $this->probe = $probe;
        $this->request = $request;

        if (!$this->probe->enable()) {
            $this->reset();

            throw new UnexpectedValueException('Cannot enable Blackfire profiler');
        }

        return true;
    }

    /**
     * Stop profiling a given request and send results in a response.
     */
    public function stop(Request $request, Response $response): bool
    {
        if ($this->probe === null || !$this->probe->isEnabled() || $this->request !== $request) {
            return false;
        }

        $this->probe->close();
        [$probeHeaderName, $probeHeaderValue] = explode(':', $this->probe->getResponseLine(), 2);
        $this->reset();
        $response->header(strtolower('x-' . $probeHeaderName), trim($probeHeaderValue));

        return true;
    }

    /**
     * Decorate a given middleware for profiling.
     */
    public function createMiddleware(callable $nextMiddleware): callable
    {
        return new ProfilerDecorator($nextMiddleware, $this);
    }

    /**
     * Reset profiling session.
     */
    private function reset(): void
    {
        if ($this->probe !== null && $this->probe->isEnabled()) {
            $this->probe->close();
        }

        $this->probe = null;
        $this->request = null;
    }
}
