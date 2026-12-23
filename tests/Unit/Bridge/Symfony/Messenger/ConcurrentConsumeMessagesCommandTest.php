<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use stdClass;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentConsumeMessagesCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentWorker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentWorkerFactory;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;
use SwooleBundle\SwooleBundle\Tests\Helper\CoroutinePause;
use SwooleBundle\SwooleBundle\Tests\Helper\SwooleFactoryFactory;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

#[CoversClass(ConcurrentConsumeMessagesCommand::class)]
#[CoversClass(ConcurrentWorkerFactory::class)]
#[CoversClass(ConcurrentWorker::class)]
final class ConcurrentConsumeMessagesCommandTest extends TestCase
{
    private int $running = 0;

    private int $peak = 0;

    #[Override]
    protected function setUp(): void
    {
        if (class_exists(ParallelExecutionStrategy::class)) {
            return;
        }

        self::markTestSkipped('messenger:consume takes --concurrency from Symfony 8.2 on.');
    }

    public function testMessagesAreHandledConcurrentlyInACoroutine(): void
    {
        $receiver = new RecordingReceiver(self::ids(12));
        $tester = $this->consumeInCoroutine(['--concurrency' => '4'], ['queue' => $receiver]);

        self::assertSame(4, $this->peak);
        self::assertCount(12, $receiver->acknowledged());
        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Consuming messages from transport "queue".', $tester->getDisplay());
    }

    public function testMessagesAreHandledOneByOneWithoutTheOption(): void
    {
        $receiver = new RecordingReceiver(self::ids(3));
        $this->consumeInCoroutine([], ['queue' => $receiver]);

        self::assertSame(1, $this->peak);
        self::assertCount(3, $receiver->acknowledged());
    }

    /**
     * Outside a coroutine there is nothing to hand a message to, and the option means what it does in Symfony.
     */
    public function testSymfonysCommandRunsOutsideACoroutine(): void
    {
        $this->expectExceptionMessageMatches('/^Parallel message execution requires/');

        new CommandTester($this->command(['queue' => new RecordingReceiver(['1'])]))
            ->execute(['receivers' => ['queue'], '--concurrency' => '4', '--stop-when-empty' => true]);
    }

    public function testTheMessageLimitStopsTheWorker(): void
    {
        $receiver = new RecordingReceiver(self::ids(10));
        $this->consumeInCoroutine(['--concurrency' => '2', '--limit' => '5'], ['queue' => $receiver]);

        self::assertCount(5, $receiver->acknowledged());
        self::assertSame(5, $receiver->left());
    }

    /**
     * A message that is fetched and not started when the worker stops stays marked as delivered.
     */
    public function testNoMoreIsFetchedThanCanBeStarted(): void
    {
        $receiver = new RecordingReceiver(self::ids(3));
        $this->consumeInCoroutine(['--concurrency' => '4'], ['queue' => $receiver]);
        self::assertSame([1], array_values(array_unique($receiver->fetchSizes())));

        $receiver = new RecordingReceiver(self::ids(3));
        $this->consumeInCoroutine(['--concurrency' => '4', '--fetch-size' => '3'], ['queue' => $receiver]);
        self::assertSame([3], array_values(array_unique($receiver->fetchSizes())));
    }

    public function testReceiversAreFoundByPatternAndByExclusion(): void
    {
        $one = new RecordingReceiver(['1']);
        $two = new RecordingReceiver(['2']);
        $other = new RecordingReceiver(['3']);
        $receivers = ['work_1' => $one, 'work_2' => $two, 'other' => $other];

        $this->consumeInCoroutine(['receivers' => ['work_.*'], '--concurrency' => '2'], $receivers);
        self::assertSame([['1'], ['2'], []], [$one->acknowledged(), $two->acknowledged(), $other->acknowledged()]);

        $this->consumeInCoroutine(
            ['receivers' => [], '--all' => true, '--exclude-receivers' => ['work_1', 'work_2'], '--concurrency' => '2'],
            $receivers,
        );
        self::assertSame(['3'], $other->acknowledged());
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideInputSymfonyRefuses')]
    public function testInputIsRefusedAsSymfonyRefusesIt(array $input): void
    {
        $refusals = [];

        foreach (['1', '2'] as $concurrency) {
            try {
                $this->consumeInCoroutine(
                    ['--concurrency' => $concurrency, ...$input],
                    ['queue' => new RecordingReceiver([])],
                );
            } catch (ExceptionInterface $exception) {
                $refusals[] = $exception->getMessage();
            }
        }

        self::assertCount(2, $refusals);
        self::assertSame($refusals[0], $refusals[1]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInputSymfonyRefuses(): iterable
    {
        yield 'an unknown receiver' => [['receivers' => ['unknown']]];
        yield 'every receiver excluded' => [
            ['receivers' => [], '--all' => true, '--exclude-receivers' => ['queue']],
        ];

        yield 'a limit of zero' => [['--limit' => '0']];
        yield 'a time limit that is no number' => [['--time-limit' => 'soon']];
        yield 'a reset interval below zero' => [['--no-reset' => '-1']];
    }

    /**
     * What a task worker does to stop the command, see ResolvedCommand.
     */
    public function testASignalStopsTheWorkerOnceWhatItIsHandlingIsDone(): void
    {
        $receiver = new RecordingReceiver(self::ids(10));
        $command = $this->command(['queue' => $receiver]);

        CoroutinePool::fromCoroutines(
            static fn(): int => new CommandTester($command)->execute(
                ['receivers' => ['queue'], '--concurrency' => '3', '--sleep' => '0.001'],
            ),
            static function () use ($command): void {
                CoroutinePause::seconds(0.005);
                $command->handleSignal(SIGTERM);
            },
        )->run();

        self::assertSame(3, $this->peak);
        self::assertCount(3, $receiver->acknowledged());
        self::assertSame(7, $receiver->left());
    }

    public function testASignalFromBeforeTheWorkerExistsIsNotLost(): void
    {
        $receiver = new RecordingReceiver(self::ids(3));
        $command = $this->command(['queue' => $receiver]);
        $command->handleSignal(SIGTERM);

        CoroutinePool::fromCoroutines(
            static fn(): int => new CommandTester($command)->execute(
                ['receivers' => ['queue'], '--concurrency' => '2'],
            ),
        )->run();

        self::assertSame(3, $receiver->left());
    }

    /**
     * ConcurrentWorkerFactory repeats what Symfony's execute() makes of these, so a new one is ignored with
     * concurrency on until it is added there. When this fails, compare the two, then update the lists.
     */
    public function testSymfonysCommandTakesNothingTheFactoryDoesNotKnow(): void
    {
        self::assertSame(
            [
                'all', 'bus', 'concurrency', 'exclude-receivers', 'failure-limit', 'fetch-size', 'keepalive', 'limit',
                'memory-limit', 'no-reset', 'queues', 'sleep', 'stop-when-empty', 'time-limit',
            ],
            self::sorted(array_keys($this->command([])->getDefinition()->getOptions())),
        );
        self::assertSame(
            [
                'routableBus', 'receiverLocator', 'eventDispatcher', 'logger', 'receiverNames',
                'resetServicesListener', 'busIds', 'rateLimiterLocator', 'signals', 'console',
                'cooldownStrategyLocator',
            ],
            array_map(
                static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                new ReflectionMethod(ConsumeMessagesCommand::class, '__construct')->getParameters(),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, ReceiverInterface> $receivers
     */
    private function consumeInCoroutine(array $input, array $receivers): CommandTester
    {
        $tester = new CommandTester($this->command($receivers));

        CoroutinePool::fromCoroutines(static fn(): int => $tester->execute(
            ['receivers' => ['queue'], '--stop-when-empty' => true, '--sleep' => '0.001', ...$input],
        ))->run();

        return $tester;
    }

    /**
     * @param array<string, ReceiverInterface> $receivers
     */
    private function command(array $receivers): ConcurrentConsumeMessagesCommand
    {
        $swoole = SwooleFactoryFactory::newInstance();
        $servicePools = new ServicePoolContainer([], $swoole);
        new CoWrapper($servicePools);
        $bus = new RoutableMessageBus(new ServiceLocator([]), new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$this->handle(...)]])),
        ]));
        $locator = new ServiceLocator(array_map(
            static fn(ReceiverInterface $receiver): Closure => static fn(): ReceiverInterface => $receiver,
            $receivers,
        ));
        $dispatcher = new EventDispatcher();
        $names = array_keys($receivers);

        $command = new ConcurrentConsumeMessagesCommand($bus, $locator, $dispatcher, null, $names);
        $command->setConcurrentWorkerFactory(
            new ConcurrentWorkerFactory($servicePools, $bus, $locator, $dispatcher, null, $names),
            $swoole,
        );

        return $command;
    }

    private function handle(stdClass $message): void
    {
        ++$this->running;
        $this->peak = max($this->peak, $this->running);

        if (Coroutine::getCid() > 0) {
            CoroutinePause::seconds(0.02);
        }

        --$this->running;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @return list<string>
     */
    private static function ids(int $count): array
    {
        return array_map(strval(...), range(1, $count));
    }
}
