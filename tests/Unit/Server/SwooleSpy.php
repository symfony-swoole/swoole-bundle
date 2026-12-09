<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Server;

use ArrayObject;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Common\Adapter\WaitGroup;
use SwooleBundle\SwooleBundle\Tests\Helper\SwooleFactoryFactory;

final class SwooleSpy implements Swoole
{
    /**
     * Any id will do, as long as it is an int - that is what tells the timer it has something it can
     * clear later, where false would mean no timer was made.
     */
    private const int TIMER_ID = 42;

    private bool $registeredTick = false;

    /**
     * @var list<int>
     */
    private array $clearedTimerIds = [];

    /**
     * @var array{0: int, 1: callable}|array{}
     */
    private array $registeredTickTuple = [];

    /**
     * -1 is outside any coroutine, which is where most of what this stands in for runs.
     */
    public function __construct(
        private readonly int $coroutineId = -1,
    ) {}

    public function tick(int $intervalMs, callable $callbackFunction, mixed ...$params): int
    {
        $this->registeredTick = true;
        $this->registeredTickTuple = [$intervalMs, $callbackFunction];

        return self::TIMER_ID;
    }

    public function clearTimer(int $timerId): bool
    {
        $this->clearedTimerIds[] = $timerId;

        return true;
    }

    /**
     * @return list<int>
     */
    public function clearedTimerIds(): array
    {
        return $this->clearedTimerIds;
    }

    public function timerId(): int
    {
        return self::TIMER_ID;
    }

    public function cpuCoresCount(): int
    {
        return 1;
    }

    public function waitGroup(int $delta = 0): WaitGroup
    {
        return SwooleFactoryFactory::newInstance()->waitGroup($delta);
    }

    public function registeredTick(): bool
    {
        return $this->registeredTick;
    }

    /**
     * @return array{0: int, 1: callable}|array{}
     */
    public function registeredTickTuple(): array
    {
        return $this->registeredTickTuple;
    }

    public function coroutineHookFlags(): int
    {
        return 0;
    }

    public function enableCoroutines(?int $flags = null): void
    {
        // not needed for tests
    }

    public function disableCoroutines(): void
    {
        // not needed for tests
    }

    public function getCoroutineId(): int
    {
        return $this->coroutineId;
    }

    public function coroutineIdExpression(): string
    {
        return (string) $this->coroutineId;
    }

    /**
     * @return ArrayObject<array-key, mixed>|null
     */
    public function getCoroutineContext(int $cid): ?ArrayObject
    {
        // not needed for tests
        return null;
    }

    public function getParentCoroutineId(int $cid): int
    {
        // not needed for tests
        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCoroutineOptions(): array
    {
        return [];
    }

    /**
     * @return array<string, int>
     */
    public function getRunningModes(): array
    {
        // not needed for tests
        return [];
    }

    public function getRunningModeFor(string $modeName): int
    {
        // not needed for tests
        return -1;
    }

    public function supportsRunningMode(string $modeName): bool
    {
        return false;
    }

    public function enableFiberContext(): void
    {
        // not needed for tests
    }
}
