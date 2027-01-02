<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use ArrayObject;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Connection;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handlers;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketHandler;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(Handlers::class)]
final class HandlersTest extends TestCase
{
    public function testKnowsThePathsAndMakesAHandlerOnce(): void
    {
        $made = new ArrayObject();
        $handlers = new Handlers(
            new ServiceLocator([
                '/live' => function () use ($made): WebSocketHandler {
                    $made->append(true);

                    return $this->handler();
                },
                '/feed' => fn(): WebSocketHandler => $this->handler(),
            ]),
            ['/feed' => true, '/live' => false],
        );

        self::assertSame(['/feed', '/live'], $handlers->paths());
        self::assertTrue($handlers->has('/live'));
        self::assertFalse($handlers->has('/live/'));
        self::assertFalse($handlers->isConcurrent('/live'));
        self::assertTrue($handlers->isConcurrent('/feed'));
        self::assertFalse($handlers->isConcurrent('/nobody'));
        self::assertSame(1, $handlers->indexOf('/live'));
        self::assertNull($handlers->indexOf('/nobody'));
        self::assertSame('/feed', $handlers->pathAt(0));
        self::assertNull($handlers->pathAt(2));

        self::assertCount(0, $made);
        self::assertSame($handlers->get('/live'), $handlers->get('/live'));
        self::assertCount(1, $made);
    }

    public function testRefusesAServiceThatIsNoHandler(): void
    {
        $handlers = new Handlers(new ServiceLocator(['/live' => static fn(): object => new stdClass()]), [
            '/live' => false,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The WebSocket handler of path "/live" must implement');

        $handlers->get('/live');
    }

    private function handler(): WebSocketHandler
    {
        return new class implements WebSocketHandler {
            public function onOpen(Connection $connection): void {}

            public function onMessage(Connection $connection, Frame $frame): void {}

            public function onClose(Connection $connection, CloseReason $reason): void {}
        };
    }
}
