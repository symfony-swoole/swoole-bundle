<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

/**
 * The server's open WebSocket connections, from any worker: pushing to a connection by id, and going over the
 * connections of a path.
 *
 * The list is shared by all workers in both running modes. Whether a push or a close reaches a connection that
 * belongs to another worker depends on the running mode and the engine: see docs/websocket.md.
 */
interface WebSocketConnections
{
    /**
     * Sends a message to the connection with that id, whichever worker it belongs to. Answers false where there is
     * no such WebSocket connection, its send buffer is full, or the engine refused the data.
     */
    public function push(int $id, string $data, bool $binary = false): bool;

    /**
     * Sends a close frame to the connection with that id and ends it. Answers false where there is no such
     * WebSocket connection.
     */
    public function close(int $id, int $code = CloseReason::NORMAL, string $reason = ''): bool;

    public function has(int $id): bool;

    /**
     * The ids of the open connections of a path.
     *
     * @return iterable<int>
     */
    public function each(string $path): iterable;

    /**
     * How many connections are open on a path, or on all paths.
     */
    public function count(?string $path = null): int;
}
