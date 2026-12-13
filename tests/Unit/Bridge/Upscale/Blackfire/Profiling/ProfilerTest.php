<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Upscale\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ProbeFactory;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\Profiler;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbe;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbeFactory;
use UnexpectedValueException;

final class ProfilerTest extends TestCase
{
    private bool $inspected = false;

    public function testARequestWithoutABlackfireQueryIsNotProfiled(): void
    {
        $probeFactory = new FakeProbeFactory();
        $profiler = new Profiler($probeFactory);

        self::assertFalse($profiler->start(self::request()));
        self::assertSame([], $probeFactory->probes());
    }

    public function testARequestIsNotProfiledWhenNoProbeCanBeMade(): void
    {
        $probeFactory = $this->createMock(ProbeFactory::class);
        $probeFactory->expects($this->once())
            ->method('createProbe')
            ->with('signature=abc')
            ->willReturn(null);

        self::assertFalse(new Profiler($probeFactory)->start(self::request('signature=abc')));
    }

    public function testOneRequestIsProfiledAtATime(): void
    {
        $probeFactory = new FakeProbeFactory();
        $profiler = new Profiler($probeFactory);

        self::assertTrue($profiler->start(self::request('first')));
        self::assertFalse($profiler->start(self::request('second')));

        self::assertCount(1, $probeFactory->probes());
        self::assertTrue($probeFactory->probes()[0]->isEnabled());
    }

    public function testAProbeThatCannotBeEnabledIsDroppedAndReported(): void
    {
        $probeFactory = new FakeProbeFactory(probesEnable: false);
        $profiler = new Profiler($probeFactory);

        foreach (['first', 'second'] as $query) {
            try {
                $profiler->start(self::request($query));
                self::fail('Starting a profile whose probe cannot be enabled has to fail.');
            } catch (UnexpectedValueException $exception) {
                self::assertSame('Cannot enable Blackfire profiler', $exception->getMessage());
            }
        }

        // The second request got a probe of its own: the first one was not kept as if it were profiling.
        self::assertCount(2, $probeFactory->probes());
    }

    public function testStoppingSendsTheProbeResponseAsAHeader(): void
    {
        $probeFactory = new FakeProbeFactory();
        $profiler = new Profiler($probeFactory);
        $request = self::request('signature=abc');
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('x-blackfire-response', FakeProbe::responseFor('signature=abc'))
            ->willReturn(true);

        self::assertTrue($profiler->start($request));
        self::assertTrue($profiler->stop($request, $response));
        self::assertSame(1, $probeFactory->probes()[0]->closeCount());

        // The profile is over: stopping again sends nothing, and the next request can be profiled.
        self::assertFalse($profiler->stop($request, $response));
        self::assertTrue($profiler->start(self::request('next')));
    }

    public function testOnlyTheProfiledRequestStopsTheProfile(): void
    {
        $profiler = new Profiler(new FakeProbeFactory());
        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('header');

        self::assertTrue($profiler->start(self::request('profiled')));
        self::assertFalse($profiler->stop(self::request('profiled'), $response));
    }

    public function testNothingIsSentWhenNoProfileWasStarted(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('header');

        self::assertFalse(new Profiler(new FakeProbeFactory())->stop(self::request(), $response));
    }

    public function testInspectProfilesTheGivenMiddlewareOnly(): void
    {
        $probeFactory = new FakeProbeFactory();
        $profiler = new Profiler($probeFactory);
        $request = self::request('signature=abc');
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('x-blackfire-response', FakeProbe::responseFor('signature=abc'))
            ->willReturn(true);

        $profiler->inspect($request, $response, function () use ($probeFactory): void {
            $this->inspected = true;
            self::assertTrue($probeFactory->probes()[0]->isEnabled());
        });

        self::assertTrue($this->inspected);
        self::assertFalse($probeFactory->probes()[0]->isEnabled());
    }

    public static function request(string|null $blackfireQuery = null): Request
    {
        $request = new Request();
        $request->header = $blackfireQuery === null ? [] : ['x-blackfire-query' => $blackfireQuery];

        return $request;
    }
}
