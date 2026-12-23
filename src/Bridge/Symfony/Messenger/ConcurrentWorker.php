<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use Symfony\Component\Messenger\Execution\MessageExecutionStrategyInterface;
use Symfony\Component\Messenger\Worker;

/**
 * EXPERIMENTAL. A messenger worker with the strategy it handles messages by and the options it runs with.
 */
final readonly class ConcurrentWorker
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        private Worker $worker,
        private MessageExecutionStrategyInterface $strategy,
        private array $options,
    ) {}

    public function run(): void
    {
        try {
            $this->worker->run($this->options);
        } finally {
            $this->strategy->shutdown();
        }
    }

    public function stop(): void
    {
        $this->worker->stop();
    }

    public function keepalive(?int $seconds): void
    {
        $this->worker->keepalive($seconds);
    }

    /**
     * @return list<string>
     */
    public function transportNames(): array
    {
        return array_values($this->worker->getMetadata()->getTransportNames());
    }
}
