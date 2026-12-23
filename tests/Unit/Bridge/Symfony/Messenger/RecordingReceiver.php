<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use Override;
use stdClass;
use Swoole\Coroutine;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Hands out one message at a time, and remembers what became of each and which coroutines it was used from.
 */
final class RecordingReceiver implements ReceiverInterface
{
    /**
     * @var list<string>
     */
    private array $acknowledged = [];

    /**
     * @var list<string>
     */
    private array $rejected = [];

    /**
     * @var list<int>
     */
    private array $usedIn = [];

    /**
     * @var list<int>
     */
    private array $fetchSizes = [];

    /**
     * @param list<string> $ids
     */
    public function __construct(private array $ids) {}

    /**
     * @param int $fetchSize an argument from Symfony 8.1 on, and in the interface only as a comment until 9
     * @return iterable<Envelope>
     */
    #[Override]
    public function get(int $fetchSize = 1): iterable
    {
        $this->fetchSizes[] = $fetchSize;
        $this->usedIn[] = Coroutine::getCid();
        $id = array_shift($this->ids);

        if ($id === null) {
            return [];
        }

        $message = new stdClass();
        $message->id = $id;

        return [new Envelope($message)];
    }

    #[Override]
    public function ack(Envelope $envelope): void
    {
        $this->usedIn[] = Coroutine::getCid();
        $this->acknowledged[] = $envelope->getMessage()->id;
    }

    #[Override]
    public function reject(Envelope $envelope): void
    {
        $this->usedIn[] = Coroutine::getCid();
        $this->rejected[] = $envelope->getMessage()->id;
    }

    /**
     * @return list<string>
     */
    public function acknowledged(): array
    {
        return $this->acknowledged;
    }

    /**
     * @return list<string>
     */
    public function rejected(): array
    {
        return $this->rejected;
    }

    /**
     * @return list<int>
     */
    public function usedIn(): array
    {
        return $this->usedIn;
    }

    /**
     * @return list<int>
     */
    public function fetchSizes(): array
    {
        return $this->fetchSizes;
    }

    public function left(): int
    {
        return count($this->ids);
    }
}
