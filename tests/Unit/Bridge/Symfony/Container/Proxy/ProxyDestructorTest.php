<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use ArrayObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ProxyManager\Configuration;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\MethodGenerator\Util\MethodForwarderGenerator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generator;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;

/**
 * A proxied destructor returns nothing. PHP 8.6 deprecates returning a value from one as it compiles the proxy, and
 * a deprecation handled then - before the proxy's class exists - fails the kernel wherever handling it needs that
 * proxy: in prod, Monolog's deprecation handler is the proxied StreamHandler.
 */
#[CoversClass(MethodForwarderGenerator::class)]
final class ProxyDestructorTest extends TestCase
{
    public function testTheProxyOfAClassWithADestructorCompilesWithoutADeprecation(): void
    {
        /** @var ArrayObject<int, string> $raised */
        $raised = new ArrayObject();
        set_error_handler(static function (int $level, string $message) use ($raised): bool {
            $raised[] = $message;

            return true;
        }, E_DEPRECATED);

        try {
            self::proxyOf(new DestructibleHolderPool());
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $raised->getArrayCopy());
    }

    public function testTheProxyStillForwardsTheDestructorToTheCoroutinesInstance(): void
    {
        $pool = new DestructibleHolderPool();
        $proxy = self::proxyOf($pool);

        $proxy->__destruct();

        self::assertSame(1, $pool->built()?->destructions());
    }

    private static function proxyOf(DestructibleHolderPool $pool): DestructibleHolder
    {
        return new Generator(new Configuration(), new SwooleSpy(coroutineId: DestructibleHolderPool::COROUTINE_ID))
            ->createProxy($pool, DestructibleHolder::class);
    }
}
