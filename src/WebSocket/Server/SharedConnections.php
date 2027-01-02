<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use SwooleBundle\SwooleBundle\Common\Adapter\WebSocketFrames;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketConnections;

/**
 * The server's WebSocket connections as every worker sees them, through the table the workers share.
 *
 * A connection of the calling worker is reached through its own object. One of another worker is sent to through
 * the server, which passes the data on to the process that holds the connection.
 *
 * @internal
 */
final readonly class SharedConnections implements WebSocketConnections
{
    public function __construct(
        private HttpServer $httpServer,
        private WebSocketServer $webSocketServer,
        private ConnectionTable $table,
        private Handlers $handlers,
        private WebSocketFrames $frames,
        private WebSocketMetrics $metrics,
    ) {}

    public function push(int $id, string $data, bool $binary = false): bool
    {
        $local = $this->webSocketServer->connection($id);

        if ($local !== null) {
            return $local->push($data, $binary);
        }

        // Only what the table knows is a WebSocket connection: the id of any other connection of the server - an
        // HTTP request in flight - must never be written to.
        if (!$this->table->has($id)) {
            return false;
        }

        if (!$this->table->isWritable($id)) {
            $this->metrics->pushRefused();

            return false;
        }

        if (!$this->httpServer->getServer()->send($id, $this->frames->message($data, $binary))) {
            $this->metrics->pushRefused();

            return false;
        }

        $this->metrics->frameOut(strlen($data));

        return true;
    }

    public function close(int $id, int $code = 1000, string $reason = ''): bool
    {
        $local = $this->webSocketServer->connection($id);

        if ($local !== null) {
            $local->close($code, $reason);

            return true;
        }

        if (!$this->table->has($id)) {
            return false;
        }

        // the connection's own worker reads the reason from here when the engine tells it about the close
        $this->table->markClosing($id, $code, $reason);
        $server = $this->httpServer->getServer();
        $server->send($id, $this->frames->close($code, $reason));

        return $server->close($id) === true;
    }

    public function has(int $id): bool
    {
        return $this->table->has($id);
    }

    /**
     * @return iterable<int>
     */
    public function each(string $path): iterable
    {
        $pathIndex = $this->handlers->indexOf($path);

        if ($pathIndex === null) {
            return [];
        }

        return $this->table->connectionIds($pathIndex);
    }

    public function count(?string $path = null): int
    {
        if ($path === null) {
            return $this->table->count();
        }

        $pathIndex = $this->handlers->indexOf($path);

        return $pathIndex === null ? 0 : $this->table->count($pathIndex);
    }
}
