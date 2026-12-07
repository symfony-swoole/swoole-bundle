<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ProxyManager\Configuration;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\ContextualAccessForwarderGenerator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\AssignedInstances;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;

/**
 * A proxy reads its instance off the pool's assigned instances, which it holds itself, and asks the pool only
 * when the coroutine has none. The questions are whether what it holds is the pool's own - so that it sees what
 * the pool assigns and gives back - and whether a clone, which gets a pool of its own, stops reading the original's.
 */
#[CoversClass(ContextualAccessForwarderGenerator::class)]
#[CoversClass(AssignedInstances::class)]
final class ProxyAssignedInstancesTest extends TestCase
{
    public function testTheProxyCallsTheInstanceAssignedToTheCoroutine(): void
    {
        $pool = new CountingHandleHolderPool();
        $proxy = self::proxyOf($pool);

        self::assertSame(1, $proxy->handleId());
        self::assertSame(2, $proxy->handleId());
        self::assertSame(1, $pool->built());
        self::assertSame([CountingHandleHolderPool::COROUTINE_ID], self::assignedTo($pool));
    }

    /**
     * Released, the instance waits in the free pool, and the coroutine's next call gets it from there through
     * get() - the proxy must not go on calling it as if it were still assigned.
     */
    public function testAfterTheReleaseTheProxyAsksThePoolAgain(): void
    {
        $pool = new CountingHandleHolderPool();
        $proxy = self::proxyOf($pool);
        $proxy->handleId();

        $pool->releaseFrom(CountingHandleHolderPool::COROUTINE_ID);
        self::assertSame([], self::assignedTo($pool));

        self::assertSame(2, $proxy->handleId());
        self::assertSame([CountingHandleHolderPool::COROUTINE_ID], self::assignedTo($pool));
    }

    /**
     * A clone wraps a clone of the instance, in a pool of its own: were it still reading the original pool's
     * assigned instances, both proxies would count on the original instance.
     */
    public function testACloneStopsReadingTheOriginalPoolsInstances(): void
    {
        $proxy = self::proxyOf(new CountingHandleHolderPool());
        $proxy->handleId();

        $clone = clone $proxy;

        self::assertSame(2, $clone->handleId());
        self::assertSame(2, $proxy->handleId());
        self::assertSame(3, $clone->handleId());
    }

    /**
     * @return list<int> the coroutines the pool's instances are assigned to
     */
    private static function assignedTo(CountingHandleHolderPool $pool): array
    {
        return array_keys($pool->assignedInstances()->byCoroutine);
    }

    private static function proxyOf(CountingHandleHolderPool $pool): MutableHandleHolder
    {
        return (new Generator(new Configuration(), new SwooleSpy(coroutineId: CountingHandleHolderPool::COROUTINE_ID)))
            ->createProxy($pool, MutableHandleHolder::class);
    }
}
