<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Upscale\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\Profiler;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\UpscaleProfilerActivator;

final class UpscaleProfilerActivatorTest extends TestCase
{
    public function testTheProfilerInstrumentsTheServer(): void
    {
        $server = $this->createStub(Server::class);
        $profiler = $this->createMock(Profiler::class);
        $profiler->expects($this->once())->method('instrument')->with($server);

        new UpscaleProfilerActivator($profiler)->activate($server);
    }
}
