<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Closure;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;

/**
 * The handshakes a worker has in the kernel, by the coroutine each one runs in - or the single one it can have
 * without coroutines.
 *
 * It is what lets the bundle's handshake controller tell an upgrade request that came in on the WebSocket port from
 * an ordinary request to the same path, and what tells the server that the kernel's answer was the upgrade and has
 * been sent.
 *
 * @internal
 */
final class Handshakes
{
    /**
     * @var array<int, PendingHandshake>
     */
    private array $pending = [];

    /**
     * @var Closure(PendingHandshake, object): void|null
     */
    private ?Closure $onUpgraded = null;

    public function __construct(private readonly Swoole $swoole) {}

    /**
     * @param Closure(PendingHandshake, object): void $onUpgraded called with the handshake and the kernel's upgrade
     *                                                            response, right after that response was sent
     */
    public function onUpgraded(Closure $onUpgraded): void
    {
        $this->onUpgraded = $onUpgraded;
    }

    public function begin(PendingHandshake $handshake): void
    {
        $this->pending[$this->swoole->getCoroutineId()] = $handshake;
    }

    public function current(): ?PendingHandshake
    {
        return $this->pending[$this->swoole->getCoroutineId()] ?? null;
    }

    /**
     * The kernel's upgrade response has been written to the connection of the current handshake.
     */
    public function upgraded(object $upgrade): void
    {
        $handshake = $this->current();

        if ($handshake === null || $this->onUpgraded === null) {
            return;
        }

        ($this->onUpgraded)($handshake, $upgrade);
    }

    public function end(): void
    {
        unset($this->pending[$this->swoole->getCoroutineId()]);
    }
}
