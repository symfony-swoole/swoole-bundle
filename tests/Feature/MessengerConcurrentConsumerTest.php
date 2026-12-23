<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Doctrine\DBAL\Connection;
use Override;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use SwooleBundle\SwooleBundle\Tests\Helper\TestToken;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Process\Process;

/**
 * EXPERIMENTAL feature - one consumer in a task worker, handling up to twenty messages of a Doctrine queue at once.
 *
 * @see docs/swoole-task-worker-commands.md
 */
final class MessengerConcurrentConsumerTest extends ServerTestCase
{
    private const array ENVIRONMENT = ['APP_ENV' => 'task_worker_messenger_concurrent'];

    private const int CONCURRENCY = 20;

    private const int WAIT_SECONDS = 60;

    #[Override]
    protected function setUp(): void
    {
        if (!class_exists(ParallelExecutionStrategy::class)) {
            self::markTestSkipped('messenger:consume takes --concurrency from Symfony 8.2 on.');
        }

        parent::setUp();

        $this->deleteVarDirectory();
    }

    /**
     * Handled one after the other, the messages would take 30 seconds of sleep alone, however fast the machine is.
     */
    public function testOneConsumerHandlesManyMessagesAtOnceAndEachOfThemOnce(): void
    {
        $this->prepareDatabase();
        $this->enqueueMessages(count: 150, sleepMs: 200);
        $server = $this->startServer();

        $this->awaitHandled(1, $server);
        $startedAt = microtime(true);
        $this->awaitHandled(150, $server);
        $seconds = microtime(true) - $startedAt;
        $left = $this->awaitEmptyQueue();

        $this->stopServer($server);

        self::assertSame(150, $this->fetchInt('SELECT COUNT(*) FROM consumed_message'));
        self::assertSame(150, $this->fetchInt('SELECT COUNT(DISTINCT message_id) FROM consumed_message'));
        self::assertSame(0, $left, 'Messages were handled and not acknowledged.');
        self::assertSame(0, $this->queued('failed'), 'A handler threw.');
        self::assertLessThan(15, $seconds, 'The messages were not handled at once.');
        self::assertSame(1, $this->fetchInt('SELECT COUNT(DISTINCT worker_pid) FROM consumed_message'));
        self::assertGreaterThan(
            self::CONCURRENCY,
            $this->fetchInt('SELECT COUNT(DISTINCT coroutine_id) FROM consumed_message'),
            'The messages were not handled in coroutines of their own.',
        );
    }

    /**
     * What is being handled is finished and acknowledged, and what is not is left for the next consumer to take at
     * once: no message stays marked as delivered, which would keep it back for the transport's redeliver_timeout.
     */
    public function testAStopFinishesWhatIsBeingHandledAndHoldsNothingBack(): void
    {
        $this->prepareDatabase();
        $this->enqueueMessages(count: 600, sleepMs: 200);
        $server = $this->startServer();

        $this->awaitHandled(self::CONCURRENCY, $server);
        $this->stopServer($server);

        $handled = $this->fetchInt('SELECT COUNT(*) FROM consumed_message');
        $output = $server->getOutput() . $server->getErrorOutput();

        self::assertStringContainsString('Swoole HTTP Server has been successfully shutdown', $output);
        self::assertLessThan(600, $handled, 'Everything was handled before the stop, so it tested nothing.');
        self::assertSame($handled, $this->fetchInt('SELECT COUNT(DISTINCT message_id) FROM consumed_message'));
        self::assertSame(600, $handled + $this->queued('default'));
        self::assertSame(0, $this->fetchInt(
            'SELECT COUNT(*) FROM messenger_messages WHERE queue_name = \'default\' AND delivered_at IS NOT NULL',
        ));
        self::assertSame(0, $this->queued('failed'), 'A handler threw.');
    }

    private function prepareDatabase(): void
    {
        foreach (
            [
                ['cache:clear'],
                ['doctrine:schema:drop', '--full-database', '--force'],
                ['doctrine:migrations:migrate', '--no-interaction'],
                ['messenger:setup-transports'],
            ] as $command
        ) {
            $this->runConsole($command);
        }
    }

    private function enqueueMessages(int $count, int $sleepMs): void
    {
        $this->runConsole(['test:messenger:enqueue', (string) $count, sprintf('--sleep-ms=%d', $sleepMs)]);
    }

    /**
     * @param list<string> $command
     */
    private function runConsole(array $command): void
    {
        $process = $this->createConsoleProcess($command, self::ENVIRONMENT);
        $process->setTimeout(self::WAIT_SECONDS);
        $process->run();

        $this->assertProcessSucceeded($process);
    }

    private function startServer(): Process
    {
        $server = $this->createConsoleProcess([
            'swoole:server:run',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
        ], self::ENVIRONMENT);
        $server->setTimeout(2 * self::WAIT_SECONDS);
        $server->start();

        return $server;
    }

    private function stopServer(Process $server): void
    {
        $server->stop(10 * TestToken::timeoutFactor());
    }

    private function awaitHandled(int $count, Process $server): void
    {
        $deadline = microtime(true) + self::WAIT_SECONDS;

        while ($this->fetchInt('SELECT COUNT(*) FROM consumed_message') < $count) {
            if (!$server->isRunning() || microtime(true) >= $deadline) {
                self::fail(sprintf(
                    'Handled %d of %d messages. Server output: %s',
                    $this->fetchInt('SELECT COUNT(*) FROM consumed_message'),
                    $count,
                    $server->getOutput() . $server->getErrorOutput(),
                ));
            }

            usleep(20_000);
        }
    }

    /**
     * A message is acknowledged after the row its handler writes is there to be counted.
     */
    private function awaitEmptyQueue(): int
    {
        $deadline = microtime(true) + 5 * TestToken::timeoutFactor();

        do {
            usleep(20_000);
            $queued = $this->queued('default');
        } while ($queued > 0 && microtime(true) < $deadline);

        return $queued;
    }

    private function queued(string $queueName): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queueName]);
    }

    /**
     * @param list<string> $parameters
     */
    private function fetchInt(string $sql, array $parameters = []): int
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        return (int) $connection->fetchOne($sql, $parameters);
    }
}
