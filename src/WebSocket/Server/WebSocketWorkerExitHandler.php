<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Swoole\Server;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerExitHandler;

/**
 * Closes a worker's WebSocket connections with 1012 when the worker begins to exit - on a reload, a stop, or its
 * request limit - and tells their handlers.
 *
 * onWorkerExit is the moment: the worker's event loop still runs, so the handlers' onClose() get their coroutines,
 * and the worker waits for them. It is raised until the worker is idle; after the first time there is nothing left
 * to close. In process mode the connections would otherwise outlive the worker and their frames would reach a
 * worker that knows nothing of them.
 *
 * @internal
 */
final readonly class WebSocketWorkerExitHandler implements WorkerExitHandler
{
    public function __construct(
        private WebSocketServer $webSocketServer,
        private ?WorkerExitHandler $decorated = null,
    ) {}

    public function handle(Server $worker, int $workerId): void
    {
        $this->webSocketServer->stopWorker();
        $this->decorated?->handle($worker, $workerId);
    }
}
