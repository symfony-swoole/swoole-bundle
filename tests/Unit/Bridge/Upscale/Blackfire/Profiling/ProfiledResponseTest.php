<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Upscale\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ProfiledResponse;

final class ProfiledResponseTest extends TestCase
{
    private int $headersAnnounced = 0;

    public function testHeadersStatusAndCookiesGoToTheWrappedResponse(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('header')->with('X-Test', 'value')->willReturn(true);
        $response->expects($this->once())->method('status')->with(201)->willReturn(true);
        $response->expects($this->once())->method('cookie')->with('name', 'value')->willReturn(true);
        $response->expects($this->once())->method('rawcookie')->with('raw', 'value')->willReturn(true);

        $profiled = $this->profiled($response);

        self::assertTrue($profiled->header('X-Test', 'value'));
        self::assertTrue($profiled->status(201));
        self::assertTrue($profiled->cookie('name', 'value'));
        self::assertTrue($profiled->rawcookie('raw', 'value'));
        self::assertSame(0, $this->headersAnnounced);
    }

    public function testTheFirstWriteAnnouncesTheHeadersOnce(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(2))->method('write')->willReturn(true);
        $response->expects($this->once())->method('end')->with(null)->willReturn(true);

        $profiled = $this->profiled($response);

        self::assertTrue($profiled->write('first'));
        self::assertTrue($profiled->write('second'));
        self::assertTrue($profiled->end());
        self::assertSame(1, $this->headersAnnounced);
    }

    public function testSendingAFileAnnouncesTheHeaders(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('sendfile')->with('/tmp/file', 1, 2)->willReturn(true);

        self::assertTrue($this->profiled($response)->sendfile('/tmp/file', 1, 2));
        self::assertSame(1, $this->headersAnnounced);
    }

    public function testItIsTheConnectionOfTheWrappedResponse(): void
    {
        $response = $this->createStub(Response::class);
        $response->fd = 42;

        self::assertSame(42, $this->profiled($response)->fd);
    }

    private function profiled(Response $response): ProfiledResponse
    {
        return new ProfiledResponse($response, function (): void {
            ++$this->headersAnnounced;
        });
    }
}
