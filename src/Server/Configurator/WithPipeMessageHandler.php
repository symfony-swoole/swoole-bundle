<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\Configurator;

use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\PipeMessageHandler\PipeMessageHandler;

final readonly class WithPipeMessageHandler implements Configurator
{
    public function __construct(
        private PipeMessageHandler $handler,
        private HttpServerConfiguration $configuration,
    ) {}

    public function configure(Server $server): void
    {
        // pipe messages are used only to pass work from task workers to event workers
        if ($this->configuration->getTaskWorkerCount() <= 0) {
            return;
        }

        $server->on('pipeMessage', $this->handler->handle(...));
    }
}
