<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use Closure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Throwable;

// Messenger sets whether a message is acknowledged through a reference it is passed.
// phpcs:disable SlevomatCodingStandard.PHP.DisallowReference

/**
 * EXPERIMENTAL. A message that a batch handler has taken, and that is acknowledged with the rest of its batch.
 *
 * @internal
 */
final class WaitingBatchMessage
{
    private bool $acknowledged;

    private readonly Closure $onHandled;

    /**
     * @param bool $acknowledged a reference that the worker sets once the message is acknowledged
     * @param callable(Envelope, string, bool &$acked, ?Throwable): void $onHandled
     */
    public function __construct(
        private readonly Envelope $envelope,
        private readonly string $transportName,
        bool &$acknowledged,
        callable $onHandled,
    ) {
        $this->acknowledged = &$acknowledged;
        $this->onHandled = $onHandled(...);
    }

    public function isAcknowledged(): bool
    {
        return $this->acknowledged;
    }

    /**
     * Has the worker go through the acknowledgements it has been sent, which is what it does whenever it is told of a
     * message. This one asks for nothing itself: it says to be acknowledged, and not to be in a batch.
     */
    public function settle(): void
    {
        $acknowledged = true;
        ($this->onHandled)(
            $this->envelope->withoutAll(NoAutoAckStamp::class),
            $this->transportName,
            $acknowledged,
            null,
        );
    }

    /**
     * Makes this the message by which the worker remembers the batch.
     */
    public function giveToWorker(): void
    {
        ($this->onHandled)($this->envelope, $this->transportName, $this->acknowledged, null);
    }
}
