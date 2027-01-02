<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket;

use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Connection;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketHandler;

/**
 * Registered by the configuration, not by an attribute, and as concurrent: "<milliseconds>:<tag>" is answered
 * with the tag after that long, so a later message can overtake an earlier one.
 */
final readonly class ConcurrentHandler implements WebSocketHandler
{
    public function onOpen(Connection $connection): void {}

    public function onMessage(Connection $connection, Frame $frame): void
    {
        [$milliseconds, $tag] = explode(':', $frame->data(), 2) + [1 => ''];
        usleep((int) $milliseconds * 1000);
        $connection->push('done:' . $tag);
    }

    public function onClose(Connection $connection, CloseReason $reason): void {}
}
