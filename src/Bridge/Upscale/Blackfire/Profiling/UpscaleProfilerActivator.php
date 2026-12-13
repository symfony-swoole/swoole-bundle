<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use Swoole\Http\Server;

final readonly class UpscaleProfilerActivator implements ProfilerActivator
{
    public function __construct(private Profiler $profiler) {}

    public function activate(Server $server): void
    {
        $this->profiler->instrument($server);
    }
}
