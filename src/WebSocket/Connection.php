<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * An open WebSocket connection, on the worker it belongs to.
 *
 * To reach a connection of another worker, or all of a path's, use {@see WebSocketConnections}.
 */
interface Connection
{
    /**
     * The engine's id of the connection (its fd), unique among the server's open connections.
     */
    public function id(): int;

    /**
     * The path the connection was opened on, which is the path its handler is registered for.
     */
    public function path(): string;

    /**
     * Sends a message. Answers false where the connection is gone or its send buffer is full; it neither waits
     * nor throws. A handler that gets false drops the message, closes the connection or waits for
     * {@see WritableAwareHandler::onWritable()}.
     */
    public function push(string $data, bool $binary = false): bool;

    /**
     * Sends a close frame and ends the connection. The handler's onClose() follows.
     */
    public function close(int $code = CloseReason::NORMAL, string $reason = ''): void;

    public function isOpen(): bool;

    /**
     * Whether a push would be taken now: the connection is open and its send buffer is below the high watermark.
     */
    public function isWritable(): bool;

    /**
     * The request of the handshake, as the kernel handled it. Read it; changing it changes nothing.
     */
    public function request(): Request;

    /**
     * The security token the handshake was authenticated with, or null where no firewall authenticated it.
     * It is kept as it was at the handshake and is not looked at again.
     */
    public function token(): ?TokenInterface;

    /**
     * The token's user, or null.
     */
    public function user(): ?UserInterface;

    /**
     * The subprotocol picked at the handshake, or null.
     */
    public function subprotocol(): ?string;

    /**
     * A bag of the connection's own, gone with it. Per-connection state belongs here.
     */
    public function attributes(): ParameterBag;
}
