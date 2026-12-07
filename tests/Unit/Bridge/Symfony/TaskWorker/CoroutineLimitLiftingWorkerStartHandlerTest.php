<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\TaskWorker;

use Co;
use PHPUnit\Framework\TestCase;
use Swoole\Server;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\CoroutineLimitLiftingWorkerStartHandler;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\WorkerStartHandler;

final class CoroutineLimitLiftingWorkerStartHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        // as the server sets it for every process before the workers start
        Co::set(['max_concurrency' => 7]);
    }

    protected function tearDown(): void
    {
        // the option is the process's: 0 takes the limit off again for the tests after this one
        Co::set(['max_concurrency' => 0]);
    }

    public function testAnHttpWorkerHasTheLimitLiftedBeforeTheHandlersItDecorates(): void
    {
        $decorated = new class implements WorkerStartHandler {
            private mixed $limitSeen = null;

            public function handle(Server $worker, int $workerId): void
            {
                $this->limitSeen = Co::getOptions()['max_concurrency'] ?? null;
            }

            public function limitSeen(): mixed
            {
                return $this->limitSeen;
            }
        };

        (new CoroutineLimitLiftingWorkerStartHandler($decorated))
            ->handle(TaskWorkerServerMock::make(taskworker: false), 0);

        self::assertSame(0, $decorated->limitSeen());
    }

    public function testATaskWorkerKeepsTheLimit(): void
    {
        $decorated = new class implements WorkerStartHandler {
            private mixed $limitSeen = null;

            public function handle(Server $worker, int $workerId): void
            {
                $this->limitSeen = Co::getOptions()['max_concurrency'] ?? null;
            }

            public function limitSeen(): mixed
            {
                return $this->limitSeen;
            }
        };

        (new CoroutineLimitLiftingWorkerStartHandler($decorated))
            ->handle(TaskWorkerServerMock::make(taskworker: true), 1);

        self::assertSame(7, $decorated->limitSeen());
    }
}
