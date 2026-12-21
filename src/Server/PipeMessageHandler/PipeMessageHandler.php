<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\PipeMessageHandler;

use Swoole\Server;

/**
 * Handles messages sent to a worker process by other worker via Swoole\Server::sendMessage().
 */
interface PipeMessageHandler
{
    public function handle(Server $server, int $srcWorkerId, mixed $message): void;
}
