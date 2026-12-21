<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use Swoole\Server;
use SwooleBundle\SwooleBundle\Server\PipeMessageHandler\PipeMessageHandler;

/**
 * Runs in an event worker and turns messages forwarded from task workers into real Swoole tasks.
 */
final readonly class TaskForwardingPipeMessageHandler implements PipeMessageHandler
{
    public function __construct(private ?PipeMessageHandler $decorated = null) {}

    public function handle(Server $server, int $srcWorkerId, mixed $message): void
    {
        if ($message instanceof TaskForwardingMessage) {
            $server->task($message->envelope);

            return;
        }

        $this->decorated?->handle($server, $srcWorkerId, $message);
    }
}
