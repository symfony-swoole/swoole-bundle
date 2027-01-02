<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Server\Config;

use Assert\InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;

#[CoversClass(Sockets::class)]
final class SocketsTest extends TestCase
{
    public function testHasNoWebSocketSocketUnlessGivenOne(): void
    {
        $server = new Socket('0.0.0.0', 9501);
        $sockets = new Sockets($server);

        self::assertFalse($sockets->hasWebSocketSocket());
        self::assertSame([], $sockets->getListenerSockets());
        self::assertSame([$server], [...$sockets->getAll()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WebSocket Socket is not defined.');

        $sockets->getWebSocketSocket();
    }

    public function testListensOnTheApiAndTheWebSocketSocketBesideItsOwn(): void
    {
        $server = new Socket('0.0.0.0', 9501);
        $api = new Socket('0.0.0.0', 9200);
        $webSocket = new Socket('0.0.0.0', 9502);
        $sockets = new Sockets($server, $api);

        $sockets->changeWebSocketSocket($webSocket);

        self::assertTrue($sockets->hasWebSocketSocket());
        self::assertSame($webSocket, $sockets->getWebSocketSocket());
        self::assertSame([$api, $webSocket], $sockets->getListenerSockets());
        self::assertSame([$server, $api, $webSocket], [...$sockets->getAll()]);

        $sockets->disableApiSocket();
        self::assertSame([$webSocket], $sockets->getListenerSockets());
    }
}
