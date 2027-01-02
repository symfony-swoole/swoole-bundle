<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

/**
 * What a connection object sends and closes through: the server of its worker.
 *
 * @internal
 */
interface ConnectionSink
{
    public function send(ServerConnection $connection, string $data, bool $binary): bool;

    public function shut(ServerConnection $connection, int $code, string $reason): void;
}
