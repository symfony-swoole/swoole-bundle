<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket;

use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\ShouldBeProxified2;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Connection;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketHandler;

/**
 * Uses a pooled service for every message. The service's pool holds ten instances at most, and a coroutine that
 * asks for an eleventh waits for one to come back: messages keep being answered only while each one's instance is
 * given back when its callback ends.
 */
final readonly class PooledServiceHandler implements WebSocketHandler
{
    public function __construct(private ShouldBeProxified2 $pooled) {}

    public function onOpen(Connection $connection): void {}

    public function onMessage(Connection $connection, Frame $frame): void
    {
        $this->pooled->hello();
        $connection->push($frame->data());
    }

    public function onClose(Connection $connection, CloseReason $reason): void {}
}
