<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemWebSocketFrames;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\WebSocketFrames as OpenSwooleWebSocketFrames;
use SwooleBundle\SwooleBundle\Bridge\Swoole\WebSocketFrames as SwooleWebSocketFrames;
use SwooleBundle\SwooleBundle\Common\Adapter\WebSocketFrames;
use SwooleBundle\SwooleBundle\Common\System\System;

/**
 * The frames of the loaded extension, byte for byte: what goes to a connection through the server's send().
 */
#[CoversClass(SystemWebSocketFrames::class)]
#[CoversClass(SwooleWebSocketFrames::class)]
#[CoversClass(OpenSwooleWebSocketFrames::class)]
final class WebSocketFramesTest extends TestCase
{
    public function testPacksUnmaskedFinalFramesOfEachKind(): void
    {
        $frames = $this->frames();

        self::assertSame("\x81\x02hi", $frames->message('hi'));
        self::assertSame("\x82\x02hi", $frames->message('hi', true));
        self::assertSame("\x89\x00", $frames->ping());
        self::assertSame("\x8a\x02hi", $frames->pong('hi'));
    }

    /**
     * The status code is the frame's own, not one the engine puts in front of it.
     */
    public function testPacksACloseFrameWithItsCodeAndReason(): void
    {
        self::assertSame("\x88\x09" . pack('n', 1012) . 'restart', $this->frames()->close(1012, 'restart'));
        self::assertSame("\x88\x02" . pack('n', 1000), $this->frames()->close(1000));
    }

    private function frames(): WebSocketFrames
    {
        $system = System::create();
        $frames = SystemWebSocketFrames::create($system);

        self::assertInstanceOf(
            $system->extension()->isOpenSwoole() ? OpenSwooleWebSocketFrames::class : SwooleWebSocketFrames::class,
            $frames,
        );

        return $frames;
    }
}
