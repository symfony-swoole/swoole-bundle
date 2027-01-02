<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

use Attribute;

/**
 * Registers a {@see WebSocketHandler} service for a path of the WebSocket port.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsWebSocketHandler
{
    /**
     * @param string $path the path clients connect to, e.g. "/live"
     * @param bool $concurrent true lets the messages of one connection be handled side by side, instead of one
     *                         after another in the order they arrived; only matters with coroutines enabled
     */
    public function __construct(
        public string $path,
        public bool $concurrent = false,
    ) {}
}
