<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\Config;

use Assert\Assertion;
use Generator;

final class Sockets
{
    private $additionalSockets;

    private ?Socket $webSocketSocket = null;

    public function __construct(
        private Socket $serverSocket,
        private ?Socket $apiSocket = null,
        Socket ...$additionalSockets,
    ) {
        $this->additionalSockets = $additionalSockets;
    }

    public function changeServerSocket(Socket $socket): void
    {
        $this->serverSocket = $socket;
    }

    public function getServerSocket(): Socket
    {
        return $this->serverSocket;
    }

    public function getApiSocket(): Socket
    {
        Assertion::isInstanceOf($this->apiSocket, Socket::class, 'API Socket is not defined.');

        return $this->apiSocket;
    }

    public function hasApiSocket(): bool
    {
        return $this->apiSocket instanceof Socket;
    }

    public function disableApiSocket(): void
    {
        $this->apiSocket = null;
    }

    public function changeApiSocket(Socket $socket): void
    {
        $this->apiSocket = $socket;
    }

    public function getWebSocketSocket(): Socket
    {
        Assertion::isInstanceOf($this->webSocketSocket, Socket::class, 'WebSocket Socket is not defined.');

        return $this->webSocketSocket;
    }

    public function hasWebSocketSocket(): bool
    {
        return $this->webSocketSocket instanceof Socket;
    }

    public function changeWebSocketSocket(Socket $socket): void
    {
        $this->webSocketSocket = $socket;
    }

    /**
     * The sockets the server listens on besides its own: the API's and the WebSocket one, where defined.
     *
     * @return list<Socket>
     */
    public function getListenerSockets(): array
    {
        $sockets = [];

        if ($this->apiSocket instanceof Socket) {
            $sockets[] = $this->apiSocket;
        }

        if ($this->webSocketSocket instanceof Socket) {
            $sockets[] = $this->webSocketSocket;
        }

        return $sockets;
    }

    /**
     * Get sockets in order:
     * - first server socket
     * - next if defined api socket
     * - next if defined WebSocket socket
     * - rest of sockets.
     */
    public function getAll(): Generator
    {
        yield $this->serverSocket;

        if ($this->hasApiSocket()) {
            yield $this->apiSocket;
        }

        if ($this->hasWebSocketSocket()) {
            yield $this->webSocketSocket;
        }

        yield from $this->additionalSockets;
    }
}
