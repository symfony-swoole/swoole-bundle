<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

/**
 * An upgrade request on the WebSocket port, while the kernel decides about it.
 *
 * @internal
 */
final readonly class PendingHandshake
{
    public function __construct(
        private int $connectionId,
        private string $path,
    ) {}

    public function connectionId(): int
    {
        return $this->connectionId;
    }

    public function path(): string
    {
        return $this->path;
    }
}
