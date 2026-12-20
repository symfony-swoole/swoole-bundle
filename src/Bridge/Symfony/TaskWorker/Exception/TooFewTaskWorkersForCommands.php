<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\Exception;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * Fewer task workers than swoole.task_worker.commands has groups: every group needs a task worker of its own.
 *
 * Thrown when the container is compiled, and again before the server starts for a worker_count only known
 * then - auto, or an env placeholder.
 */
final class TooFewTaskWorkersForCommands extends InvalidConfigurationException
{
    public static function forGroups(int $groups, int $workerCount): self
    {
        return new self(sprintf(
            'swoole.task_worker.commands configures %d task worker(s) but '
            . 'swoole.task_worker.settings.worker_count is %d. Every command group needs a task '
            . 'worker of its own, so raise worker_count to at least %d or remove some groups.',
            $groups,
            $workerCount,
            $groups,
        ));
    }
}
