<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Swoole\Server;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStartHandler;

/**
 * Starts the WebSocket heartbeat in every worker that takes connections.
 *
 * @internal
 */
final readonly class WebSocketWorkerStartHandler implements WorkerStartHandler
{
    public function __construct(
        private WebSocketServer $webSocketServer,
        private ?WorkerStartHandler $decorated = null,
    ) {}

    public function handle(Server $worker, int $workerId): void
    {
        $this->decorated?->handle($worker, $workerId);

        if ($worker->taskworker) {
            return;
        }

        $this->webSocketServer->startWorker($workerId);
    }
}
