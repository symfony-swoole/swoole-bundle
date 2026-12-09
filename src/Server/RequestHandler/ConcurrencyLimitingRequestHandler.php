<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\RequestHandler;

use Co;
use Swoole\Coroutine\Channel;
use Swoole\Http\Request;
use Swoole\Http\Response;

/**
 * Lets at most $maxConcurrency requests of a worker run at once, keeps at most $maxQueued more waiting for a turn,
 * and answers any request beyond that with 503 Service Unavailable at once.
 *
 * A request the worker has taken costs its memory whether it runs or waits: the engine's request and response
 * objects and what it parsed - some 90 KiB a request on Swoole 6 and 145 KiB on OpenSwoole 26, before the
 * application touches it. Neither runtime limits how many requests a worker takes: OpenSwoole's own
 * max_concurrency (Co::set()) limits how many coroutines run, but each one over it is created all the same and
 * waits, spinning through the reactor on every turn of the loop, and Swoole has no such option for coroutines at
 * all. Past saturation, a worker then holds every request its clients have sent until memory_limit kills it.
 * With $maxQueued set, a worker holds at most $maxConcurrency + $maxQueued requests, and the clients over that
 * hear 503 instead of waiting on a worker that is about to die.
 *
 * A request waits on a channel, in the order the requests came, without spinning. Its turn is given back from a
 * deferred callback registered before any other of the request's coroutine, so it runs after every other one -
 * after the coroutine's pooled services have been given back - and the next request finds them free.
 */
final class ConcurrencyLimitingRequestHandler implements RequestHandler
{
    /**
     * One element a turn: popped to run, pushed back when the request's coroutine ends. Made in the worker, on its
     * first request: a channel belongs to the process that made it.
     */
    private ?Channel $turns = null;

    private int $queued = 0;

    /**
     * @param int|null $maxQueued null lets every request over $maxConcurrency wait; the bundle's configuration
     *                           always gives a bound, max_concurrency unless max_queued_requests is set
     */
    public function __construct(
        private readonly RequestHandler $decorated,
        private readonly int $maxConcurrency,
        private readonly ?int $maxQueued = null,
    ) {}

    public function handle(Request $request, Response $response): void
    {
        $turns = $this->turns ??= $this->newTurns();

        if ($turns->isEmpty()) {
            if ($this->maxQueued !== null && $this->queued >= $this->maxQueued) {
                $this->refuse($response);

                return;
            }

            ++$this->queued;

            try {
                $turns->pop();
            } finally {
                --$this->queued;
            }
        } else {
            $turns->pop();
        }

        Co::defer(static function () use ($turns): void {
            $turns->push(true);
        });

        $this->decorated->handle($request, $response);
    }

    private function newTurns(): Channel
    {
        $turns = new Channel($this->maxConcurrency);

        for ($i = 0; $i < $this->maxConcurrency; ++$i) {
            $turns->push(true);
        }

        return $turns;
    }

    private function refuse(Response $response): void
    {
        $response->status(503);
        $response->header('Content-Type', 'text/plain');
        $response->header('Retry-After', '1');
        $response->end('Service Unavailable');
    }
}
