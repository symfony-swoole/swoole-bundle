<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Psr\Log\LoggerInterface;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;

/**
 * Writes the access log's line for a WebSocket connection that closed: the path, the close code and how long the
 * connection was open. The handshake has a line of its own, the request's.
 *
 * @internal
 */
final readonly class ConnectionLog
{
    public function __construct(private LoggerInterface $accessLogLogger) {}

    public function closed(ServerConnection $connection, CloseReason $reason, float $now): void
    {
        $this->accessLogLogger->info(sprintf(
            '%s - "WEBSOCKET CLOSE %s" %d "%s" %.3f',
            $connection->request()->getClientIp() ?? '-',
            $connection->path(),
            $reason->code(),
            $reason->reason(),
            max(0.0, $now - $connection->openedAt()),
        ), [
            'connection' => $connection->id(),
            'close_code' => $reason->code(),
            'close_by_peer' => $reason->byPeer(),
            'duration' => max(0.0, $now - $connection->openedAt()),
        ]);
    }
}
