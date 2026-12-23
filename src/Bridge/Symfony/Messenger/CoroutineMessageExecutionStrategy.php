<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use Closure;
use Override;
use Swoole\Coroutine\Channel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Execution\MessageExecutionCallback;
use Symfony\Component\Messenger\Execution\MessageExecutionStrategyInterface;
use Symfony\Component\Messenger\Execution\SyncMessageExecutionStrategy;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Throwable;

// Messenger sets whether a message is acknowledged through a reference it is passed.
// phpcs:disable SlevomatCodingStandard.PHP.DisallowReference

/**
 * EXPERIMENTAL. Handles each message of one messenger worker in a coroutine of its own, up to $concurrency at once.
 *
 * A message waiting on I/O then holds up nothing but itself: the worker goes on fetching and handing out messages
 * until $concurrency of them are being handled, and waits for the first to finish only then.
 *
 * Only the handling moves to another coroutine. What the worker does about the outcome - the ack or the reject, the
 * retry, every worker event - happens in the coroutine the worker runs in, when it calls wait() or flush(): the
 * transport is only ever used from there, which a transport acknowledging on the channel it received from needs.
 *
 * Needs Symfony 8.2 or later. In 8.1 the worker leaves the handling to a strategy too, but acknowledges in another way.
 */
final class CoroutineMessageExecutionStrategy implements MessageExecutionStrategyInterface
{
    /**
     * The outcomes the worker has not dealt with yet, one for each message whose handling has ended. It never holds
     * more than $concurrency of them, so pushing to it never waits.
     */
    private readonly Channel $outcomes;

    private int $inFlight = 0;

    /**
     * The messages a batch handler has taken and not acknowledged yet.
     *
     * The worker remembers one message for each batch handler, the last it was given, and flushes the batch as long
     * as that one is not acknowledged. In the order they are received, the last is always in the batch that is still
     * open. Handled at once, they end in any order: the last to end can be of a batch that is done, and the worker
     * would never flush the one that is not.
     *
     * @var array<int, WaitingBatchMessage>
     */
    private array $waitingInBatches = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ServicePoolContainer $servicePools,
        private readonly int $concurrency,
    ) {
        $this->outcomes = new Channel($concurrency);
    }

    #[Override]
    public function execute(Envelope $envelope, string $transportName, callable $onHandled): void
    {
        ++$this->inFlight;

        CoWrapper::go(function () use ($envelope, $transportName, $onHandled): void {
            $outcome = $this->handle($envelope, $transportName, $onHandled);
            // Given back here and not left to the end of the coroutine: the push below switches to the worker there
            // and then, and the message it starts next would find these instances still taken.
            $this->servicePools->releaseFromCoroutine();
            $this->outcomes->push($outcome);
        });
    }

    #[Override]
    public function shouldPauseConsumption(): bool
    {
        return $this->inFlight >= $this->concurrency;
    }

    #[Override]
    public function wait(callable $onHandled, ?float $timeout = null): bool
    {
        if ($this->inFlight === 0) {
            return false;
        }

        $outcome = $this->outcomes->pop($timeout ?? -1);

        if (!$outcome instanceof Closure) {
            return false;
        }

        // Before the outcome, which can throw: a listener of the worker's events or the transport itself.
        --$this->inFlight;
        $outcome();

        return true;
    }

    /**
     * Only true asks for the messages being handled to be waited for. Anything else is the worker looking in between
     * two messages, and takes what has ended so far.
     */
    #[Override]
    public function flush(callable $onHandled, bool|float $force = false): bool
    {
        $flushed = false;

        while ($this->inFlight > 0 && ($force === true || !$this->outcomes->isEmpty())) {
            $flushed = $this->wait($onHandled) || $flushed;
        }

        $this->rememberOpenBatches();

        return $flushed;
    }

    /**
     * Waits for what is still being handled, which is something only when the worker ended on an exception: a worker
     * that stops flushes first. Its transports are closed by then, so nothing is acknowledged, and the transport
     * delivers those messages again.
     */
    #[Override]
    public function shutdown(): void
    {
        while ($this->inFlight > 0) {
            $this->outcomes->pop(-1);
            --$this->inFlight;
        }
    }

    /**
     * @param callable(Envelope, string, bool &$acked, ?Throwable): void $onHandled
     * @return Closure(): void what is left for the worker to do about the message, in its own coroutine
     */
    private function handle(Envelope $envelope, string $transportName, callable $onHandled): Closure
    {
        $outcome = null;

        // The acknowledgements of batch handlers do not wait for the outcome. One can come long after it, when a later
        // message completes the batch, and all it does is to put itself on the worker's list.
        $acknowledge = static function (
            string $transportName,
            Envelope $envelope,
            ?Throwable $error = null,
            ?Closure $combine = null,
        ) use ($onHandled): void {
            if (!$onHandled instanceof MessageExecutionCallback) {
                return;
            }

            $onHandled->acknowledge($transportName, $envelope, $error, $combine);
        };

        // One for each message, since it keeps the acknowledgements of the dispatch it is in on itself.
        new SyncMessageExecutionStrategy($this->bus, $acknowledge)->execute(
            $envelope,
            $transportName,
            new MessageExecutionCallback(
                function (
                    Envelope $envelope,
                    string $transportName,
                    bool &$acked,
                    ?Throwable $error = null,
                ) use ($onHandled, &$outcome): void {
                    // $acked stays the reference it is: it is set once every batch handler has acknowledged.
                    $outcome = function () use ($onHandled, $envelope, $transportName, &$acked, $error): void {
                        if ($envelope->last(NoAutoAckStamp::class) === null) {
                            $onHandled($envelope, $transportName, $acked, $error);

                            return;
                        }

                        $this->leaveInBatch(new WaitingBatchMessage($envelope, $transportName, $acked, $onHandled));
                    };
                },
                $acknowledge,
            ),
        );

        return $outcome ?? static function (): void {};
    }

    private function leaveInBatch(WaitingBatchMessage $message): void
    {
        // Its batch can be done by now, and then the worker must not remember it.
        $message->settle();

        if ($message->isAcknowledged()) {
            return;
        }

        $this->waitingInBatches[] = $message;
        $message->giveToWorker();
    }

    /**
     * Gives the worker the messages of the open batches again when others were acknowledged, since one of those may be
     * the one it remembers.
     */
    private function rememberOpenBatches(): void
    {
        $waiting = array_filter(
            $this->waitingInBatches,
            static fn(WaitingBatchMessage $message): bool => !$message->isAcknowledged(),
        );

        if (count($waiting) === count($this->waitingInBatches)) {
            return;
        }

        $this->waitingInBatches = $waiting;

        foreach ($waiting as $message) {
            $message->giveToWorker();
        }
    }
}
