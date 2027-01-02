<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

/**
 * Why a connection ended: the status code of RFC 6455, section 7.4, and the text that came with it.
 */
final readonly class CloseReason
{
    public const int NORMAL = 1000;
    public const int GOING_AWAY = 1001;
    public const int PROTOCOL_ERROR = 1002;

    /**
     * Never sent: the peer's close frame carried no code.
     */
    public const int NO_STATUS = 1005;

    /**
     * Never sent: the connection went without a close frame.
     */
    public const int ABNORMAL = 1006;
    public const int MESSAGE_TOO_BIG = 1009;
    public const int INTERNAL_ERROR = 1011;
    public const int SERVICE_RESTART = 1012;
    public const int TRY_AGAIN_LATER = 1013;

    public function __construct(
        private int $code,
        private string $reason = '',
        private bool $byPeer = false,
    ) {}

    public function code(): int
    {
        return $this->code;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * Whether the other side ended the connection, with a close frame or by dropping it, rather than the server.
     */
    public function byPeer(): bool
    {
        return $this->byPeer;
    }
}
