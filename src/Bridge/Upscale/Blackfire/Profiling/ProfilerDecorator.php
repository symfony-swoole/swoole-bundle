<?php

/**
 * Copied from upscale/swoole-blackfire 4.3.0 (https://github.com/upscalesoftware/swoole-blackfire) and changed
 * to the bundle's code style. Copyright © Upscale Software. Licensed under the Apache License 2.0, see
 * ../LICENSE-upscale-swoole-blackfire.txt.
 */

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use Closure;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Upscale\Swoole\Reflection\Http\Response\Observable;

final readonly class ProfilerDecorator
{
    private Closure $subject;

    public function __construct(callable $subject, private Profiler $profiler)
    {
        $this->subject = Closure::fromCallable($subject);
    }

    /**
     * Invoke the underlying middleware surrounding it with the profiler start/stop calls.
     */
    public function __invoke(Request $request, Response $response): void
    {
        if (!$this->profiler->start($request)) {
            ($this->subject)($request, $response);

            return;
        }

        try {
            $observedResponse = new Observable($response);
            $observedResponse->onHeadersSentBefore(function () use ($request, $response): void {
                $this->profiler->stop($request, $response);
            });
            ($this->subject)($request, $observedResponse);
        } finally {
            $this->profiler->stop($request, $response);
        }
    }
}
