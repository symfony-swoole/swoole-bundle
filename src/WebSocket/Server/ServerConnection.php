<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Connection;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A connection as its worker keeps it: what a handler sees of it, and what the server tracks about it.
 *
 * @internal
 */
final class ServerConnection implements Connection
{
    private readonly ParameterBag $attributes;

    private bool $open = true;

    private bool $writable = true;

    /**
     * A callback of the connection is running, or about to: the next message waits. True from the start, since
     * onOpen() comes first.
     */
    private bool $busy = true;

    /**
     * @var list<Frame>
     */
    private array $pending = [];

    private ?CloseReason $closeReason = null;

    private bool $closeAnnounced = false;

    private float $lastSeenAt;

    private float $lastPingAt;

    public function __construct(
        private readonly int $id,
        private readonly string $path,
        private readonly Request $request,
        private readonly ?TokenInterface $token,
        private readonly ?string $subprotocol,
        private readonly ConnectionSink $sink,
        private readonly float $openedAt,
    ) {
        $this->attributes = new ParameterBag();
        $this->lastSeenAt = $openedAt;
        $this->lastPingAt = $openedAt;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function push(string $data, bool $binary = false): bool
    {
        return $this->sink->send($this, $data, $binary);
    }

    public function close(int $code = CloseReason::NORMAL, string $reason = ''): void
    {
        $this->sink->shut($this, $code, $reason);
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function isWritable(): bool
    {
        return $this->open && $this->writable;
    }

    public function request(): Request
    {
        return $this->request;
    }

    public function token(): ?TokenInterface
    {
        return $this->token;
    }

    public function user(): ?UserInterface
    {
        return $this->token?->getUser();
    }

    public function subprotocol(): ?string
    {
        return $this->subprotocol;
    }

    public function attributes(): ParameterBag
    {
        return $this->attributes;
    }

    public function openedAt(): float
    {
        return $this->openedAt;
    }

    public function markWritable(bool $writable): void
    {
        $this->writable = $writable;
    }

    /**
     * Whether the buffer had filled up, which is what makes its draining worth telling the handler about.
     */
    public function hadFullBuffer(): bool
    {
        return !$this->writable;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function markBusy(bool $busy): void
    {
        $this->busy = $busy;
    }

    /**
     * Keeps a message for when the running callback returns. Answers false where $limit messages wait already.
     */
    public function enqueue(Frame $message, int $limit): bool
    {
        if (count($this->pending) >= $limit) {
            return false;
        }

        $this->pending[] = $message;

        return true;
    }

    public function dequeue(): ?Frame
    {
        return array_shift($this->pending);
    }

    /**
     * Why the connection is about to end, known before the engine says it has: the peer's close frame came, or
     * the server is closing it. The first reason stays.
     */
    public function closingWith(CloseReason $reason): void
    {
        $this->closeReason ??= $reason;
    }

    /**
     * The connection is over. Answers false where it already was: it ends once.
     */
    public function end(CloseReason $reason): bool
    {
        if (!$this->open) {
            return false;
        }

        $this->open = false;
        $this->pending = [];
        $this->closeReason ??= $reason;

        return true;
    }

    public function closeReason(): ?CloseReason
    {
        return $this->closeReason;
    }

    /**
     * Whether the handler still has to hear that the connection is over. True once.
     */
    public function takeCloseAnnouncement(): bool
    {
        if ($this->open || $this->closeAnnounced) {
            return false;
        }

        return $this->closeAnnounced = true;
    }

    public function seen(float $now): void
    {
        $this->lastSeenAt = $now;
    }

    public function lastSeenAt(): float
    {
        return $this->lastSeenAt;
    }

    public function pinged(float $now): void
    {
        $this->lastPingAt = $now;
    }

    public function lastPingAt(): float
    {
        return $this->lastPingAt;
    }
}
