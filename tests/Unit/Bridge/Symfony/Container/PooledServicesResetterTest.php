<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\PooledServicesResetter;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\UnmanagedFactoryServicePool;
use SwooleBundle\SwooleBundle\Component\Locking\Mutex;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\ServicePool\ResettableSpy;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;

/**
 * The pools and the resetter read the coroutine id from the same SwooleSpy, -1, so the pools assign to the caller
 * as the resetter sees it.
 */
#[CoversClass(PooledServicesResetter::class)]
final class PooledServicesResetterTest extends TestCase
{
    public function testTheInstanceTheCoroutineHoldsIsReset(): void
    {
        $pool = self::pool();
        $instance = $pool->get();

        (new PooledServicesResetter([[$pool, ['reset']]], new SwooleSpy()))->reset();

        self::assertSame(1, $instance->resetCallCount());
    }

    /**
     * A free instance was reset when the coroutine before let it go, so the resetter must not take one out of the
     * pool just to reset it.
     */
    public function testNoInstanceIsTakenOutOfThePoolForAReset(): void
    {
        $pool = self::pool();

        (new PooledServicesResetter([[$pool, ['reset']]], new SwooleSpy()))->reset();

        self::assertNull($pool->getAssigned());
    }

    public function testAnOptionalMethodTheInstanceLacksIsSkipped(): void
    {
        $pool = self::pool();
        $instance = $pool->get();

        (new PooledServicesResetter([[$pool, ['?clear', 'reset']]], new SwooleSpy()))->reset();

        self::assertSame(1, $instance->resetCallCount());
    }

    public function testEveryServiceIsResetEvenWhenOneThrows(): void
    {
        $failing = self::pool(static fn(): object => new class {
            public function reset(): void
            {
                throw new RuntimeException('reset blew up');
            }
        });
        $failing->get();
        $healthy = self::pool();
        $instance = $healthy->get();

        try {
            (new PooledServicesResetter([[$failing, ['reset']], [$healthy, ['reset']]], new SwooleSpy()))->reset();
            self::fail('the failure was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('reset blew up', $e->getMessage());
        }

        self::assertSame(1, $instance->resetCallCount());
    }

    /**
     * @param (Closure(): object)|null $instantiator
     * @return UnmanagedFactoryServicePool<object>
     */
    private static function pool(?Closure $instantiator = null): UnmanagedFactoryServicePool
    {
        return new UnmanagedFactoryServicePool(
            $instantiator ?? static fn(): ResettableSpy => new ResettableSpy(),
            new SwooleSpy(),
            new class implements Mutex {
                #[Override]
                public function acquire(): void {}

                #[Override]
                public function release(): void {}

                #[Override]
                public function isAcquired(): bool
                {
                    return false;
                }
            },
        );
    }
}
