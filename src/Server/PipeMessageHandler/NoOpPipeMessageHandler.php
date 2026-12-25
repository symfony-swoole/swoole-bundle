<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\PipeMessageHandler;

use Swoole\Server;

final class NoOpPipeMessageHandler implements PipeMessageHandler
{
    public function handle(Server $server, int $srcWorkerId, mixed $message): void
    {
        // noop
    }
}
