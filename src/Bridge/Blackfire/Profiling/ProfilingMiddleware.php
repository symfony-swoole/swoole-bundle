<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Closure;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Server\Middleware\Middleware;

final readonly class ProfilingMiddleware implements Middleware
{
    private Closure $nextMiddleware;

    public function __construct(callable $nextMiddleware, private Profiler $profiler)
    {
        $this->nextMiddleware = Closure::fromCallable($nextMiddleware);
    }

    public function __invoke(Request $request, Response $response): void
    {
        $profile = $this->profiler->start($request);

        if ($profile === null) {
            ($this->nextMiddleware)($request, $response);

            return;
        }

        $profiledResponse = new ProfiledResponse($response, $profile);

        try {
            ($this->nextMiddleware)($request, $profiledResponse);
        } finally {
            $profiledResponse->stopProfile();
        }
    }
}
