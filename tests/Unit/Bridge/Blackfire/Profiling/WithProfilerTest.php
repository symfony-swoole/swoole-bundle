<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\ProfilingMiddleware;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\WithProfiler;
use SwooleBundle\SwooleBundle\Server\Middleware\MiddlewareInjector;

final class WithProfilerTest extends TestCase
{
    private bool $handled = false;

    public function testItsMiddlewareProfilesWithTheProfilerAndThenHandlesTheRequest(): void
    {
        $request = new Request();
        $profiler = $this->createMock(Profiler::class);
        $profiler->expects($this->once())->method('start')->with($request)->willReturn(null);

        $middleware = new WithProfiler(new MiddlewareInjector(), $profiler)->createMiddleware(function (): void {
            $this->handled = true;
        });

        self::assertInstanceOf(ProfilingMiddleware::class, $middleware);
        $middleware($request, $this->createStub(Response::class));
        self::assertTrue($this->handled);
    }
}
