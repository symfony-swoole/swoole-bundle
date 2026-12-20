<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\TaskWorker;

use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\Exception\TooFewTaskWorkersForCommands;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\RefuseTooFewTaskWorkersForCommands;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;

/**
 * The runtime half of refusing fewer task workers than command groups - the half that sees a worker_count
 * the container only had as auto or an env placeholder.
 */
final class RefuseTooFewTaskWorkersForCommandsTest extends TestCase
{
    public function testThatAWorkerForEachGroupIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        $this->guard(taskWorkerCount: 2, commandGroups: 2)->check();
    }

    public function testThatMoreWorkersThanGroupsAreAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        $this->guard(taskWorkerCount: 8, commandGroups: 2)->check();
    }

    public function testThatTooFewWorkersAreRefused(): void
    {
        $this->expectException(TooFewTaskWorkersForCommands::class);
        $this->expectExceptionMessage('worker_count is 1. Every command group needs a task worker of its own');

        $this->guard(taskWorkerCount: 1, commandGroups: 3)->check();
    }

    private function guard(int $taskWorkerCount, int $commandGroups): RefuseTooFewTaskWorkersForCommands
    {
        $configuration = $this->createStub(HttpServerConfiguration::class);
        $configuration->method('getTaskWorkerCount')
            ->willReturn($taskWorkerCount);

        return new RefuseTooFewTaskWorkersForCommands($configuration, $commandGroups);
    }
}
