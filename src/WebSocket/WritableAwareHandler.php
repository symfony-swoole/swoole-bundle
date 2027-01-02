<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

/**
 * A handler that wants to know when a connection that refused a push takes data again.
 */
interface WritableAwareHandler extends WebSocketHandler
{
    /**
     * The connection's send buffer, which had filled up to the high watermark, has drained to the low one.
     *
     * Called once each time the buffer went from full to drained, on the connection's own worker.
     */
    public function onWritable(Connection $connection): void;
}
