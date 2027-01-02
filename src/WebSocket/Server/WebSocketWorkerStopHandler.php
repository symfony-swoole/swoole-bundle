<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Swoole\Server;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStopHandler;

/**
 * The last chance to close a worker's WebSocket connections: for a worker that stopped without onWorkerExit having
 * been raised. Nothing is left to do where it was.
 *
 * @internal
 */
final readonly class WebSocketWorkerStopHandler implements WorkerStopHandler
{
    public function __construct(
        private WebSocketServer $webSocketServer,
        private ?WorkerStopHandler $decorated = null,
    ) {}

    public function handle(Server $worker, int $workerId): void
    {
        if (!$worker->taskworker && $this->webSocketServer->connectionCount() > 0) {
            $this->webSocketServer->stopWorker();
        }

        $this->decorated?->handle($worker, $workerId);
    }
}
