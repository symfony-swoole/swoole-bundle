<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use Assert\InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketSettings;

#[CoversClass(WebSocketSettings::class)]
final class WebSocketSettingsTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int|null}>
     */
    public static function heartbeats(): iterable
    {
        yield 'neither a ping nor a timeout' => [0, 0, null];
        yield 'a quarter of the shorter one' => [25, 60, 5000];
        yield 'a quarter of the ping interval' => [4, 60, 1000];
        yield 'a quarter of the idle timeout' => [0, 2, 500];
        yield 'never more often than four times a second' => [0, 1, 250];
        yield 'never less often than every five seconds' => [300, 900, 5000];
    }

    #[DataProvider('heartbeats')]
    public function testLooksAtItsConnectionsOftenEnoughForWhatItHasToDo(
        int $pingInterval,
        int $idleTimeout,
        ?int $expectedMilliseconds,
    ): void {
        $settings = new WebSocketSettings(pingInterval: $pingInterval, idleTimeout: $idleTimeout);

        self::assertSame($expectedMilliseconds, $settings->heartbeatIntervalMs());
    }

    public function testTheLowWatermarkIsBelowTheHighOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('buffer_low_watermark must be below buffer_high_watermark');

        new WebSocketSettings(bufferHighWatermark: 1024, bufferLowWatermark: 1024);
    }

    public function testKeepsWhatItIsGiven(): void
    {
        $settings = new WebSocketSettings(1000, 5, 15, ['v1'], 2048, 512, 50, 8);

        self::assertSame(1000, $settings->maxFrameSize());
        self::assertSame(5, $settings->pingInterval());
        self::assertSame(15, $settings->idleTimeout());
        self::assertSame(['v1'], $settings->subprotocols());
        self::assertSame(2048, $settings->bufferHighWatermark());
        self::assertSame(512, $settings->bufferLowWatermark());
        self::assertSame(50, $settings->maxConnections());
        self::assertSame(8, $settings->maxPendingMessages());
    }
}
