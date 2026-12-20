<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker;

use Override;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\Exception\TooFewTaskWorkersForCommands;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;

/**
 * EXPERIMENTAL. Refuses to start a server with fewer task workers than command groups.
 *
 * The extension refuses that at compile time whenever worker_count is a number. This is for the rest:
 * auto is the number of CPU cores of the machine the server runs on, and an env placeholder is a number
 * only once the server runs. Configurators run in the master before anything is forked, so the server
 * exits with the reason instead of starting without some of its commands.
 *
 * @see Exception\TooFewTaskWorkersForCommands
 */
final readonly class RefuseTooFewTaskWorkersForCommands implements Configurator
{
    public function __construct(
        private HttpServerConfiguration $configuration,
        private int $commandGroups,
    ) {}

    #[Override]
    public function configure(Server $server): void
    {
        $this->check();
    }

    /**
     * Apart from configure() so it can be asked without a server, which binding a port is the price of.
     *
     * @throws TooFewTaskWorkersForCommands
     */
    public function check(): void
    {
        $workerCount = $this->configuration->getTaskWorkerCount();

        if ($workerCount >= $this->commandGroups) {
            return;
        }

        throw TooFewTaskWorkersForCommands::forGroups($this->commandGroups, $workerCount);
    }
}
