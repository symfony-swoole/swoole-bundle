<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Assert\Assertion;

/**
 * What swoole.http_server.websocket.settings holds.
 *
 * @internal
 */
final readonly class WebSocketSettings
{
    /**
     * @param int $maxFrameSize bytes; a longer message closes the connection with 1009
     * @param int $pingInterval seconds between the server's pings; 0 sends none
     * @param int $idleTimeout seconds without a frame from the client before the server closes with 1001; 0 never
     * @param list<string> $subprotocols offered at the handshake, in order of preference
     * @param int $bufferHighWatermark bytes queued for a connection from which push() answers false
     * @param int $bufferLowWatermark bytes queued down to which the buffer drains before onWritable() is called
     * @param int $maxConnections how many open connections the server keeps track of
     * @param int $maxPendingMessages messages of one connection that may wait for its handler; one more closes it
     */
    public function __construct(
        private int $maxFrameSize = 262144,
        private int $pingInterval = 25,
        private int $idleTimeout = 60,
        private array $subprotocols = [],
        private int $bufferHighWatermark = 1048576,
        private int $bufferLowWatermark = 65536,
        private int $maxConnections = 10000,
        private int $maxPendingMessages = 1024,
    ) {
        Assertion::greaterThan($maxFrameSize, 0, 'max_frame_size must be greater than 0, got "%s".');
        Assertion::greaterOrEqualThan($pingInterval, 0, 'ping_interval cannot be negative, got "%s".');
        Assertion::greaterOrEqualThan($idleTimeout, 0, 'idle_timeout cannot be negative, got "%s".');
        Assertion::greaterThan($bufferHighWatermark, 0, 'buffer_high_watermark must be greater than 0, got "%s".');
        Assertion::between(
            $bufferLowWatermark,
            0,
            $bufferHighWatermark - 1,
            'buffer_low_watermark must be below buffer_high_watermark, got "%s".',
        );
        Assertion::greaterThan($maxConnections, 0, 'max_connections must be greater than 0, got "%s".');
        Assertion::greaterThan($maxPendingMessages, 0, 'max_pending_messages must be greater than 0, got "%s".');
    }

    public function maxFrameSize(): int
    {
        return $this->maxFrameSize;
    }

    public function pingInterval(): int
    {
        return $this->pingInterval;
    }

    public function idleTimeout(): int
    {
        return $this->idleTimeout;
    }

    /**
     * @return list<string>
     */
    public function subprotocols(): array
    {
        return $this->subprotocols;
    }

    public function bufferHighWatermark(): int
    {
        return $this->bufferHighWatermark;
    }

    public function bufferLowWatermark(): int
    {
        return $this->bufferLowWatermark;
    }

    public function maxConnections(): int
    {
        return $this->maxConnections;
    }

    public function maxPendingMessages(): int
    {
        return $this->maxPendingMessages;
    }

    /**
     * How often a worker looks at its connections for a ping that is due or a client that went silent, in
     * milliseconds, or null when it has neither to do.
     */
    public function heartbeatIntervalMs(): ?int
    {
        $periods = array_filter([$this->pingInterval, $this->idleTimeout]);

        if ($periods === []) {
            return null;
        }

        return (int) max(250, min(5000, min($periods) * 1000 / 4));
    }
}
