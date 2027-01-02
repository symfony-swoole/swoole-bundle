<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use SwooleBundle\SwooleBundle\WebSocket\Server\ConnectionSink;
use SwooleBundle\SwooleBundle\WebSocket\Server\ServerConnection;

final class RecordingConnectionSink implements ConnectionSink
{
    /**
     * @var list<array{string, bool}>
     */
    private array $sent = [];

    /**
     * @var list<array{int, string}>
     */
    private array $shut = [];

    public function send(ServerConnection $connection, string $data, bool $binary): bool
    {
        $this->sent[] = [$data, $binary];

        return true;
    }

    public function shut(ServerConnection $connection, int $code, string $reason): void
    {
        $this->shut[] = [$code, $reason];
    }

    /**
     * @return list<array{string, bool}>
     */
    public function sentMessages(): array
    {
        return $this->sent;
    }

    /**
     * @return list<array{int, string}>
     */
    public function closes(): array
    {
        return $this->shut;
    }
}
