<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ProxyManager\Configuration;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\UnsetProperties;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\StaticServicePool;

/**
 * PHP refuses to unset a property with hooks, and a proxy unsets every property it inherits - so a class
 * with one could not be proxied at all. Symfony 8.2's kernel has one, and the kernel is always proxied.
 */
#[CoversClass(UnsetProperties::class)]
final class HookedPropertyProxyTest extends TestCase
{
    public function testAClassWithAHookedPropertyIsProxiedAndReachesThePooledInstance(): void
    {
        $pooled = new HookedPropertyHolder(['pooled']);
        $proxy = (new Generator(new Configuration(), SystemSwooleFactory::newFactoryInstance()->newInstance()))
            ->createProxy(new StaticServicePool($pooled), $pooled::class);

        self::assertSame(['pooled'], $proxy->items());
        self::assertSame($pooled, $proxy->getContextualObject());
    }
}
