<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Monolog;

use Closure;
use Monolog\LogRecord;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Component\Concurrency\ConsumerRetention;
use SwooleBundle\SwooleBundle\Component\Concurrency\SerialQueue;

/**
 * Makes a Monolog stream based handler safe to share between coroutines.
 *
 * A single instance is used by every coroutine of a worker: {@see MonologProcessor} keeps these handlers out of the
 * service pools, which their `kernel.reset` tag would put them in. Monolog's stream handling is not built for that:
 * the resource is opened with a check-then-open which two coroutines can pass at the same time, and the state used
 * to detect write failures and log rotation is overwritten across the yields happening inside fopen()/fwrite().
 *
 * Instead of locking around all of that, every write is handed to a {@see SerialQueue}, which replays them
 * one at a time in a single consumer coroutine. Only one coroutine is ever inside the original write(), so
 * none of that state can be observed by anyone else and the upstream implementation is used as it is.
 *
 * The stream is opened by that consumer, which is why the queue's consumer is pinned and why closing is
 * handed over to it as well instead of being done where it is asked for: closing a file from a coroutine other
 * than the one that opened it is the exact violation this trait exists to avoid.
 *
 * The stream outlives the request, though. Monolog closes the file on reset so that an externally rotated one
 * is picked up, which from Monolog 3.10 on its write() does by itself: before every write it compares the
 * inode at the file's path with the one it opened, and opens the file again once they differ - moved away,
 * or deleted. Closing on reset on top of that only meant opening the file again for the first line of every
 * request, and in a coroutine an open goes through the runtime's thread pool and yields. So a reset leaves
 * the stream as it is, and it is closed by close() - or by the consumer as it leaves, which in a server
 * worker is when the worker exits (see {@see ConsumerRetention}): a worker that serves a request only every
 * few seconds keeps its file open, and its consumer, from one request to the next.
 *
 * As a side effect logging stops blocking the request coroutine on disk IO.
 */
trait CoroutineSafeWrites
{
    /**
     * Enough headroom for bursts of logging while still applying backpressure instead of growing forever.
     */
    private const int WRITE_QUEUE_CAPACITY = 4096;

    private SerialQueue|null $writeQueue = null;

    private Swoole|null $swoole = null;

    private ConsumerRetention|null $consumerRetention = null;

    public function setSwoole(Swoole $swoole): void
    {
        $this->swoole = $swoole;
    }

    public function setConsumerRetention(ConsumerRetention $consumerRetention): void
    {
        $this->consumerRetention = $consumerRetention;
    }

    /**
     * Nothing queued may outlive the stream it is meant to be written to - which the queue takes care of by
     * itself here, since the close is queued up behind everything submitted before it.
     */
    public function close(): void
    {
        $this->inWriteQueue(function (): void {
            parent::close();
        });
    }

    /**
     * Resets the processors as Monolog does, and keeps the stream open: see the trait's description.
     *
     * Monolog's reset() is nothing but that and a close, so with the close left out there is nothing in it for
     * the consumer to do. The processors are not the consumer's: they run where a record is handled, in the
     * coroutine that logs, before anything is queued. So they are reset right here, and nobody waits.
     *
     * Waiting is what handing the reset over cost: these handlers are reset once per request or message, and
     * a task run in the consumer runs behind every line queued before it, each of which is written out first.
     * Where the stream is a pipe whose reader falls behind - a server's output relayed by another process -
     * that was a request waiting seconds before it had even started, on a logger that had nothing to log.
     */
    public function reset(): void
    {
        $this->resetProcessors();
    }

    /**
     * Queues the line, and deliberately not the record that produced it.
     *
     * Monolog formats before it writes - `AbstractProcessingHandler::handle()` sets `$record->formatted`
     * and only then calls this - so by here the bytes already exist and the record is of no further use
     * to a stream handler, which reads nothing but `formatted`.
     *
     * That distinction is the whole of this method. A payload is held by the consumer until it pops the
     * next one, so whatever a record still references is finally released **in the consumer's coroutine**
     * rather than in the one that logged - and released means destructed. A record carries far more than
     * it looks: anything logged with an exception in its context carries that exception's trace, and PHP
     * keeps every frame's *arguments* unless `zend.exception_ignore_args` is on. One failed HTTP call is
     * enough to put a live response in there, whose destructor then tears down its buffer stream and its
     * connection's DNS cache from a coroutine that never made the request. With fiber context checking on
     * that is not a warning, it is the worker gone - measured at twenty-eight dead workers in a single
     * end-to-end run, from calls that had merely failed.
     *
     * Stripping the context and the extra leaves a record of scalars, an enum and a DateTimeImmutable:
     * nothing whose destruction anybody can observe. It cannot go stale either, since the formatter has
     * already read them.
     *
     * Ownership release is the other tool for handing an object between coroutines, and it cannot reach
     * this: it works from a declared class and property, and a value sitting in an exception's trace
     * arguments is on no property path at all.
     */
    protected function write(LogRecord $record): void
    {
        $this->writeQueue()->submit($record->with(
            context: [],
            extra: [],
            formatted: $record->formatted,
        ));
    }

    /**
     * Nothing has been written yet while there is no queue, so there is no stream anybody could own and the
     * task can be done right here.
     *
     * @param Closure(): void $task
     */
    private function inWriteQueue(Closure $task): void
    {
        if ($this->writeQueue === null) {
            $task();

            return;
        }

        $this->writeQueue->runInConsumer($task);
    }

    private function writeQueue(): SerialQueue
    {
        return $this->writeQueue ??= new SerialQueue(
            $this->swoole ?? SystemSwooleFactory::newFactoryInstance()->newInstance(),
            function (mixed $record): void {
                if (!$record instanceof LogRecord) {
                    return;
                }

                parent::write($record);
            },
            self::WRITE_QUEUE_CAPACITY,
            // the stream belongs to the consumer coroutine, so it cannot be left open for the next one
            function (): void {
                parent::close();
            },
            SerialQueue::DEFAULT_IDLE_TIMEOUT_SECONDS,
            $this->consumerRetention,
        );
    }
}
