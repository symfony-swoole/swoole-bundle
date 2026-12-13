<?php

/**
 * Copied from upscale/swoole-blackfire 4.3.0 (https://github.com/upscalesoftware/swoole-blackfire) and changed
 * to the bundle's code style. Copyright © Upscale Software. Licensed under the Apache License 2.0
 * (https://www.apache.org/licenses/LICENSE-2.0).
 */

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use Closure;
use Swoole\Http\Request;
use Swoole\Http\Response;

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
            ($this->subject)($request, new ProfiledResponse($response, function () use ($request, $response): void {
                $this->profiler->stop($request, $response);
            }));
        } finally {
            $this->profiler->stop($request, $response);
        }
    }
}
