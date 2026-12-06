<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\Configurator;

use Co;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;

final readonly class WithHttpServerConfiguration implements Configurator
{
    public function __construct(
        private HttpServerConfiguration $configuration,
        private Swoole $swoole,
    ) {}

    public function configure(Server $server): void
    {
        $server->set($this->configuration->getSwooleSettings());

        $defaultSocket = $this->configuration->getServerSocket();
        if ($defaultSocket->port() === 0) {
            $this->configuration->changeServerSocket($defaultSocket->withPort($server->port));
        }

        if ($this->configuration->isFiberContextEnabled()) {
            $this->swoole->enableFiberContext();
        }

        $maxConcurrency = $this->configuration->getMaxConcurrency();

        if ($maxConcurrency === null) {
            return;
        }

        // The runtime's limit, for task workers: there each task runs in a coroutine of its own with nothing of the
        // bundle in front of it. Set here, before the workers start, so a task worker counts every coroutine it has
        // from the first one - OpenSwoole counts a coroutine down as it ends whether or not it counted it up, and a
        // limit set later underflows its count and stops the worker for good. Http workers lift it again as they
        // start (CoroutineLimitLiftingWorkerStartHandler): ConcurrencyLimitingRequestHandler limits their requests.
        Co::set(['max_concurrency' => $maxConcurrency]);
    }
}
