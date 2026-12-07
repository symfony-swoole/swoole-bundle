<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use ProxyManager\Configuration;
use ReflectionClass;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\UnsetProperties;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\StaticServicePool;

/**
 * PHP refuses to unset a property with hooks, and a proxy unsets every property it inherits - so a class
 * with one could not be proxied at all. Symfony 8.2's kernel has one, and the kernel is always proxied.
 */
#[CoversClass(UnsetProperties::class)]
#[RequiresPhp('>= 8.4.0')]
final class HookedPropertyProxyTest extends TestCase
{
    public function testAClassWithAHookedPropertyIsProxiedAndReachesThePooledInstance(): void
    {
        $pooled = self::newHookedPropertyHolder(['pooled']);
        $proxy = (new Generator(new Configuration(), SystemSwooleFactory::newFactoryInstance()->newInstance()))
            ->createProxy(new StaticServicePool($pooled), $pooled::class);

        self::assertSame(['pooled'], $proxy->items());
        self::assertSame($pooled, $proxy->getContextualObject());
    }

    /**
     * A virtual hooked property over a private array - the shape of Symfony 8.2's
     * `AbstractKernel::$bundleClasses`. Not final, because removing `final` from a proxied class is
     * z-engine's job, and z-engine is not loaded in unit tests.
     *
     * @param list<string> $items
     */
    private static function newHookedPropertyHolder(array $items): ItemsHolder
    {
        $class = __NAMESPACE__ . '\HookedPropertyHolder';

        if (!class_exists($class, false)) {
            eval(sprintf(
                <<<'PHP'
                    namespace %s;

                    class HookedPropertyHolder implements ItemsHolder
                    {
                        private array $store = [];

                        protected array $items {
                            get => $this->store;
                            set (array $items) {
                                $this->store = $items;
                            }
                        }

                        public function __construct(array $items)
                        {
                            $this->items = $items;
                        }

                        public function items(): array
                        {
                            return $this->items;
                        }
                    }
                    PHP,
                __NAMESPACE__,
            ));
        }

        $holder = (new ReflectionClass($class))->newInstance($items);
        self::assertInstanceOf(ItemsHolder::class, $holder);

        return $holder;
    }
}
