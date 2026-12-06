<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\Configurator;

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

        // max_concurrency is not handed to the runtime (OpenSwoole's Co::set(['max_concurrency' => ...])): there
        // a coroutine over the limit is still created, holds its request and spins until its turn, and timers wait
        // behind requests. ConcurrencyLimitingRequestHandler limits the requests instead.
    }
}
