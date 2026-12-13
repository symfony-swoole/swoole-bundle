<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Blackfire\Profiling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\BlackfireProfiler;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\ProbeFactory;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbe;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbeFactory;

final class BlackfireProfilerTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function requestsNotAskingForAProfile(): iterable
    {
        yield 'no header' => [[]];
        yield 'empty header' => [['x-blackfire-query' => '']];
        yield 'header not a string' => [['x-blackfire-query' => ['a', 'b']]];
    }

    /**
     * @param array<string, mixed> $headers
     */
    #[DataProvider('requestsNotAskingForAProfile')]
    public function testARequestNotAskingForAProfileIsNotProfiled(array $headers): void
    {
        $probeFactory = new FakeProbeFactory();
        $request = new Request();
        $request->header = $headers;

        self::assertNull(new BlackfireProfiler($probeFactory)->start($request));
        self::assertSame([], $probeFactory->probes());
    }

    public function testARequestIsNotProfiledWhenNoProbeCanBeMade(): void
    {
        $probeFactory = $this->createMock(ProbeFactory::class);
        $probeFactory->expects($this->once())
            ->method('createProbe')
            ->with('signature=abc')
            ->willReturn(null);

        self::assertNull(new BlackfireProfiler($probeFactory)->start(self::request('signature=abc')));
    }

    public function testARequestAskingForAProfileIsProfiledWithAProbeOfItsQuery(): void
    {
        $probeFactory = new FakeProbeFactory();
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('x-blackfire-response', FakeProbe::responseFor('signature=abc'))
            ->willReturn(true);

        $profile = new BlackfireProfiler($probeFactory)->start(self::request('signature=abc'));

        self::assertNotNull($profile);
        self::assertCount(1, $probeFactory->probes());
        self::assertTrue($probeFactory->probes()[0]->isEnabled());

        $profile->stop($response);

        self::assertSame(1, $probeFactory->probes()[0]->closeCount());
    }

    public function testAProbeThatCannotBeEnabledAnswersWithItsError(): void
    {
        $probeFactory = new FakeProbeFactory(probesEnable: false);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('x-blackfire-error', FakeProbe::ERROR)
            ->willReturn(true);

        $profile = new BlackfireProfiler($probeFactory)->start(self::request('signature=abc'));

        self::assertNotNull($profile);
        $profile->stop($response);

        // A probe that never profiled is not closed: there is nothing of it to send.
        self::assertSame(0, $probeFactory->probes()[0]->closeCount());
    }

    private static function request(string $blackfireQuery): Request
    {
        $request = new Request();
        $request->header = ['x-blackfire-query' => $blackfireQuery];

        return $request;
    }
}
