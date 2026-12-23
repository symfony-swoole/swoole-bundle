<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use ArrayObject;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolEntry;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentWorker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\CoroutineMessageExecutionStrategy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\WaitingBatchMessage;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;
use SwooleBundle\SwooleBundle\Tests\Helper\CoroutinePause;
use SwooleBundle\SwooleBundle\Tests\Helper\SwooleFactoryFactory;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\ServicePool\ServicePoolSpy;
use Symfony\Component\Clock\Clock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Worker;

/**
 * Run through messenger's own Worker, since what it makes of the strategy's answers is what matters.
 */
#[CoversClass(CoroutineMessageExecutionStrategy::class)]
#[CoversClass(WaitingBatchMessage::class)]
final class CoroutineMessageExecutionStrategyTest extends TestCase
{
    private const float STUCK_SECONDS = 0.3;

    #[Override]
    protected function setUp(): void
    {
        if (class_exists(ParallelExecutionStrategy::class)) {
            return;
        }

        self::markTestSkipped('The strategy is written against the messenger of Symfony 8.2.');
    }

    public function testMessagesStuckOnIoDoNotHoldUpTheOthers(): void
    {
        /** @var ArrayObject<int, string> $finished */
        $finished = new ArrayObject();
        $receiver = new RecordingReceiver(['stuck-1', 'stuck-2', 'quick-1', 'quick-2', 'quick-3']);

        $this->consume($receiver, 4, static function (stdClass $message) use ($finished): void {
            CoroutinePause::seconds(str_starts_with($message->id, 'stuck') ? self::STUCK_SECONDS : 0.002);
            $finished->append($message->id);
        });

        self::assertSame(['quick-1', 'quick-2', 'quick-3'], array_slice($finished->getArrayCopy(), 0, 3));
        self::assertEqualsCanonicalizing(
            ['stuck-1', 'stuck-2', 'quick-1', 'quick-2', 'quick-3'],
            $receiver->acknowledged(),
        );
    }

    public function testNoMoreMessagesAreHandledAtOnceThanAllowed(): void
    {
        /** @var ArrayObject<string, true> $running */
        $running = new ArrayObject();
        /** @var ArrayObject<int, int> $runningAtOnce */
        $runningAtOnce = new ArrayObject();
        $receiver = new RecordingReceiver(self::ids(20));

        $this->consume($receiver, 3, static function (stdClass $message) use ($running, $runningAtOnce): void {
            $running['#' . $message->id] = true;
            $runningAtOnce->append(count($running));
            CoroutinePause::seconds(0.002);
            unset($running['#' . $message->id]);
        });

        self::assertSame(3, max([0, ...$runningAtOnce->getArrayCopy()]));
        self::assertCount(20, $receiver->acknowledged());
    }

    /**
     * A transport such as AMQP's can only acknowledge a message where it received it.
     */
    public function testTheTransportIsUsedFromTheCoroutineOfTheWorkerOnly(): void
    {
        /** @var ArrayObject<int, int> $handledIn */
        $handledIn = new ArrayObject();
        $receiver = new RecordingReceiver(self::ids(5));

        $this->consume($receiver, 5, static function () use ($handledIn): void {
            $handledIn->append(Coroutine::getCid());
            CoroutinePause::seconds(0.002);
        });

        self::assertCount(1, array_unique($receiver->usedIn()));
        self::assertCount(5, array_unique($handledIn->getArrayCopy()));
        self::assertNotContains($receiver->usedIn()[0], $handledIn->getArrayCopy());
    }

    public function testAFailedMessageIsRejectedAndTheOthersAreNot(): void
    {
        $receiver = new RecordingReceiver(['1', '2', '3']);

        $this->consume($receiver, 3, static function (stdClass $message): void {
            CoroutinePause::seconds(0.002);

            if ($message->id === '2') {
                throw new RuntimeException('failed');
            }
        });

        self::assertSame(['2'], $receiver->rejected());
        self::assertEqualsCanonicalizing(['1', '3'], $receiver->acknowledged());
    }

    public function testWhatIsBeingHandledIsFinishedAndAcknowledgedWhenTheWorkerStops(): void
    {
        $receiver = new RecordingReceiver(self::ids(10));
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            WorkerMessageHandledEvent::class,
            static function () use ($dispatcher): void {
                $dispatcher->addListener(
                    WorkerRunningEvent::class,
                    static fn(WorkerRunningEvent $event) => $event->getWorker()->stop(),
                );
            },
        );

        $this->consume($receiver, 3, static function (): void {
            CoroutinePause::seconds(0.01);
        }, $dispatcher);

        // the first one done lets one more in, and that is when the worker hears it should stop
        self::assertCount(4, $receiver->acknowledged());
        self::assertSame(6, $receiver->left());
    }

    /**
     * The worker ends on whatever a listener throws. The messages still being handled then are waited for, so that
     * nothing of them outlives the command, and are left to be delivered again.
     */
    public function testAnExceptionThatEndsTheWorkerWaitsForWhatIsBeingHandled(): void
    {
        /** @var ArrayObject<int, string> $finished */
        $finished = new ArrayObject();
        $receiver = new RecordingReceiver(['quick', 'stuck']);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (): never {
            throw new RuntimeException('a listener failed');
        });

        try {
            $this->consume($receiver, 2, static function (stdClass $message) use ($finished): void {
                CoroutinePause::seconds($message->id === 'stuck' ? 0.05 : 0.002);
                $finished->append($message->id);
            }, $dispatcher);
            self::fail('The worker went on.');
        } catch (RuntimeException $exception) {
            self::assertSame('a listener failed', $exception->getMessage());
        }

        self::assertSame(['quick', 'stuck'], $finished->getArrayCopy());
        self::assertSame([], $receiver->acknowledged());
    }

    /**
     * The first message of a batch is acknowledged by the last one, from another coroutine and long after its own has
     * ended.
     */
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([7])]
    public function testABatchHandlerAcknowledgesEveryMessageOnce(int $concurrency): void
    {
        $handler = new BatchOfThreeHandler();
        $receiver = new RecordingReceiver(self::ids(7));

        $this->consume($receiver, $concurrency, $handler);

        self::assertEqualsCanonicalizing(self::ids(7), $receiver->acknowledged());
        self::assertSame([], $receiver->rejected());
        self::assertSame([3, 3, 1], $handler->batchSizes());
    }

    /**
     * The fourth message opens a second batch, and only then does the first one end, whose batch is still being
     * processed. That makes the first the message the worker remembers the handler by, and once it is acknowledged the
     * worker would take the handler to be done, and never flush the batch the fourth waits in.
     */
    public function testAMessageThatEndsLateDoesNotMakeTheWorkerForgetTheBatchThatIsStillOpen(): void
    {
        /** @var ArrayObject<string, true> $steps */
        $steps = new ArrayObject();
        $receiver = new RecordingReceiver(self::ids(4));
        // Each pause after a step gives the worker the time to hear of a message that has ended.
        $handler = new BatchOfThreeHandler(
            static function (stdClass $message) use ($steps): void {
                if ($message->id !== '4') {
                    return;
                }

                CoroutinePause::until(static fn(): bool => isset($steps['first batch closed']));
            },
            static function () use ($steps): void {
                $steps['first batch closed'] = true;
                CoroutinePause::until(static fn(): bool => isset($steps['first message ended']));
                CoroutinePause::seconds(0.02);
            },
        );
        $handlerBesides = static function (stdClass $message) use ($steps): void {
            if ($message->id === '4') {
                $steps['fourth message ended'] = true;
            }

            if ($message->id !== '1') {
                return;
            }

            CoroutinePause::until(static fn(): bool => isset($steps['fourth message ended']));
            CoroutinePause::seconds(0.02);
            $steps['first message ended'] = true;
        };

        $this->consume($receiver, 4, $handler, null, null, $handlerBesides);

        self::assertSame([3, 1], $handler->batchSizes());
        self::assertEqualsCanonicalizing(self::ids(4), $receiver->acknowledged());
    }

    /**
     * The next message starts as soon as the worker hears about this one, and can need an instance from a pool
     * that is at its limit.
     */
    public function testTheServicesOfAMessageAreGivenBackBeforeTheNextOneStarts(): void
    {
        $pool = new ServicePoolSpy();
        /** @var ArrayObject<int, bool> $releasedBefore */
        $releasedBefore = new ArrayObject();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            WorkerMessageReceivedEvent::class,
            static function () use ($pool, $releasedBefore): void {
                $releasedBefore->append($pool->releaseFromCoroutineCallCount() > 0);
            },
        );

        $this->consume(new RecordingReceiver(self::ids(3)), 1, static function (): void {
            CoroutinePause::seconds(0.002);
        }, $dispatcher, $pool);

        self::assertSame([false, true, true], $releasedBefore->getArrayCopy());
    }

    /**
     * @param callable(stdClass): mixed ...$moreHandlers
     */
    private function consume(
        RecordingReceiver $receiver,
        int $concurrency,
        callable $handler,
        ?EventDispatcher $dispatcher = null,
        ?ServicePoolSpy $pool = null,
        callable ...$moreHandlers,
    ): void {
        $servicePools = new ServicePoolContainer(
            $pool === null ? [] : [new ServicePoolEntry($pool)],
            SwooleFactoryFactory::newInstance(),
        );
        new CoWrapper($servicePools);
        $bus = new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$handler, ...$moreHandlers]])),
        ]);

        $consume = static function () use ($receiver, $concurrency, $bus, $servicePools, $dispatcher): void {
            $strategy = new CoroutineMessageExecutionStrategy($bus, $servicePools, $concurrency);
            $worker = new Worker(
                ['queue' => $receiver],
                $bus,
                $dispatcher ?? new EventDispatcher(),
                null,
                null,
                new Clock(),
                $strategy,
            );

            new ConcurrentWorker($worker, $strategy, ['sleep' => 1000, 'stop_when_empty' => true])->run();
        };

        CoroutinePool::fromCoroutines($consume)->run();
    }

    /**
     * @return list<string>
     */
    private static function ids(int $count): array
    {
        return array_map(strval(...), range(1, $count));
    }
}
