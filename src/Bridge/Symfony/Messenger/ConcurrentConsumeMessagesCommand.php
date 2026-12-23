<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use LogicException;
use Override;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;

/**
 * EXPERIMENTAL. `messenger:consume` whose `--concurrency` handles messages in coroutines when it runs in one.
 *
 * Symfony's own handles them in processes of their own, through amphp/parallel. Everything but that is Symfony's
 * command: without the option, or outside a coroutine - `bin/console messenger:consume` - it runs as it always has.
 *
 * ConcurrentMessengerConsumerPass puts it in place of Symfony's when coroutines are on.
 *
 * Not final, because the command is pooled when a task worker runs it, and the pool's proxy extends it.
 */
#[AsCommand(name: 'messenger:consume', description: 'Consume messages')]
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal
class ConcurrentConsumeMessagesCommand extends ConsumeMessagesCommand
{
    private ?ConcurrentWorkerFactory $workerFactory = null;

    private ?Swoole $swoole = null;

    private ?ConcurrentWorker $concurrentWorker = null;

    /**
     * A stop can come before there is a worker to stop: the task worker watches for one from before the command runs.
     */
    private bool $stopRequested = false;

    /**
     * Not constructor arguments: the constructor stays Symfony's, whatever it takes next.
     */
    public function setConcurrentWorkerFactory(ConcurrentWorkerFactory $workerFactory, Swoole $swoole): void
    {
        $this->workerFactory = $workerFactory;
        $this->swoole = $swoole;
    }

    /**
     * Symfony's reaches only the worker that Symfony's execute() made.
     */
    #[Override]
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if ($signal === SIGALRM && $this->concurrentWorker !== null) {
            $this->concurrentWorker->keepalive($this->getApplication()?->getAlarmInterval());

            return false;
        }

        if ($signal !== SIGALRM) {
            $this->stopRequested = true;
        }

        if ($this->concurrentWorker === null) {
            return parent::handleSignal($signal, $previousExitCode);
        }

        $this->concurrentWorker->stop();

        return false;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            /** @var int|numeric-string $concurrency */
            $concurrency = $input->getOption('concurrency');

            if ((int) $concurrency <= 1 || $this->swoole === null || $this->swoole->getCoroutineId() <= 0) {
                return parent::execute($input, $output);
            }

            return $this->consumeConcurrently($input, $output, (int) $concurrency);
        } finally {
            $this->concurrentWorker = null;
            $this->stopRequested = false;
        }
    }

    private function consumeConcurrently(InputInterface $input, OutputInterface $output, int $concurrency): int
    {
        if ($this->workerFactory === null) {
            throw new LogicException('The command was given no factory of concurrent workers.');
        }

        $worker = $this->workerFactory->create($input);
        $transportNames = $worker->transportNames();

        new SymfonyStyle($input, $output)->success(sprintf(
            'Consuming messages from transport%s "%s".',
            count($transportNames) > 1 ? 's' : '',
            implode(', ', $transportNames),
        ));
        new SymfonyStyle($input, $output)->getErrorStyle()->comment(sprintf(
            'Handling up to %d messages at once, each in a coroutine of its own.',
            $concurrency,
        ));

        $this->concurrentWorker = $worker;

        if ($this->stopRequested) {
            $worker->stop();
        }

        $worker->run();

        return self::SUCCESS;
    }
}
