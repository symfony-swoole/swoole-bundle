<?php

/**
 * Copied from upscale/swoole-blackfire 4.3.0 (https://github.com/upscalesoftware/swoole-blackfire) and changed
 * to the bundle's code style. Copyright © Upscale Software. Licensed under the Apache License 2.0, see
 * ../LICENSE-upscale-swoole-blackfire.txt.
 */

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use BlackfireProbe;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use UnexpectedValueException;
use Upscale\Swoole\Reflection\Http\Server as UpscaleServer;

/**
 * Not final: an application can extend it to decide differently when a profile starts and stops.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class Profiler
{
    private BlackfireProbe|null $probe = null;

    private Request|null $request = null;

    /**
     * Install profiler instrumentation.
     */
    public function instrument(Server $server): void
    {
        $server = new UpscaleServer($server);
        $server->setMiddleware($this->wrap($server->getMiddleware()));
    }

    /**
     * Invoke a given middleware decorated for profiling.
     */
    public function inspect(Request $request, Response $response, callable $middleware): void
    {
        $middleware = $this->wrap($middleware);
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

        $this->probe = new BlackfireProbe($request->header['x-blackfire-query']);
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
    private function wrap(callable $middleware): ProfilerDecorator
    {
        return new ProfilerDecorator($middleware, $this);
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
