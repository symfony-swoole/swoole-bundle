<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\WorkerHandler;

use Co;
use Override;
use Swoole\Server;

/**
 * Lifts the runtime's limit on how many coroutines run at once - OpenSwoole's Co::set(['max_concurrency' => ...]),
 * which the server sets for every process before the workers start - in an http worker, before anything else of it
 * starts.
 *
 * In an http worker a coroutine over that limit is still created with its request, and spins through the reactor
 * until its turn, holding the request's memory all the while; and timers, coroutines too, wait behind the requests.
 * ConcurrencyLimitingRequestHandler limits an http worker's requests instead. A task worker keeps the limit: its
 * tasks have nothing of the bundle in front of them that could make them wait.
 *
 * Lifted, never set here: OpenSwoole counts a coroutine down as it ends whether or not it counted it up, so a limit
 * set while a coroutine runs - this very handler runs in one - underflows the count, and the worker never starts a
 * coroutine again. Lifting leaves a count that is no longer looked at. Swoole has no such option for coroutines and
 * ignores it either way.
 */
final readonly class CoroutineLimitLiftingWorkerStartHandler implements WorkerStartHandler
{
    public function __construct(
        private WorkerStartHandler $decorated,
    ) {}

    #[Override]
    public function handle(Server $server, int $workerId): void
    {
        if (!$server->taskworker) {
            Co::set(['max_concurrency' => 0]);
        }

        $this->decorated->handle($server, $workerId);
    }
}
