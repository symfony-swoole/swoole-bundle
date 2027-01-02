<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

/**
 * Handles the WebSocket connections of one path.
 *
 * A handler is one service for every connection of its worker: what belongs to a connection goes into
 * {@see Connection::attributes()}, not into the handler's properties.
 *
 * Each call runs in a coroutine of its own when coroutines are enabled, and the pooled and stateful services
 * it used are given back when it returns, as after a request. The calls of one connection come one after another,
 * in the order the frames arrived, unless the handler is registered as concurrent.
 */
interface WebSocketHandler
{
    /**
     * The connection is open: the handshake passed.
     */
    public function onOpen(Connection $connection): void;

    public function onMessage(Connection $connection, Frame $frame): void;

    /**
     * Called once, whoever closed the connection, and when its worker stops.
     */
    public function onClose(Connection $connection, CloseReason $reason): void;
}
