<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use Closure;
use stdClass;
use SwooleBundle\SwooleBundle\Tests\Helper\CoroutinePause;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;

final class BatchOfThreeHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    /**
     * @var list<int>
     */
    private array $batchSizes = [];

    /**
     * @param (Closure(stdClass): void)|null $beforeJoining runs before a message joins its batch
     * @param (Closure(): void)|null $whileProcessing runs after a batch is closed and before it is acknowledged
     */
    public function __construct(
        private readonly ?Closure $beforeJoining = null,
        private readonly ?Closure $whileProcessing = null,
    ) {}

    public function __invoke(stdClass $message, ?Acknowledger $ack = null): mixed
    {
        CoroutinePause::seconds(0.002);
        ($this->beforeJoining ?? static function (): void {})($message);

        return $this->handle($message, $ack);
    }

    /**
     * @return list<int>
     */
    public function batchSizes(): array
    {
        return $this->batchSizes;
    }

    /**
     * @param list<array{0: stdClass, 1: Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        $this->batchSizes[] = count($jobs);
        CoroutinePause::seconds(0.002);
        ($this->whileProcessing ?? static function (): void {})();

        foreach ($jobs as [$message, $ack]) {
            $ack->ack($message->id);
        }
    }

    private function getBatchSize(): int
    {
        return 3;
    }
}
