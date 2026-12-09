<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjects;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyGhostExample;
use Symfony\Component\VarExporter\LazyObjectInterface;

#[CoversClass(LazyObjects::class)]
final class LazyObjectsTest extends TestCase
{
    public function testAnObjectThatIsNotLazyIsNotUninitialized(): void
    {
        self::assertFalse(LazyObjects::isUninitialized(new stdClass()));
    }

    #[RequiresPhp('>= 8.4.0')]
    public function testANativeGhostIsInitialized(): void
    {
        $ghost = (new ReflectionClass(LazyGhostExample::class))->newLazyGhost(
            static function (LazyGhostExample $object): void {
                $object->__construct('ghost');
            },
        );

        self::assertTrue(LazyObjects::isUninitialized($ghost));

        LazyObjects::initialize($ghost);

        self::assertFalse(LazyObjects::isUninitialized($ghost));
        self::assertSame('ghost is constructed', $ghost->describe());
    }

    #[RequiresPhp('>= 8.4.0')]
    public function testANativeProxyIsInitialized(): void
    {
        $proxy = (new ReflectionClass(LazyGhostExample::class))->newLazyProxy(
            static fn(): LazyGhostExample => new LazyGhostExample('proxied'),
        );

        self::assertTrue(LazyObjects::isUninitialized($proxy));

        LazyObjects::initialize($proxy);

        self::assertFalse(LazyObjects::isUninitialized($proxy));
        self::assertSame('proxied is constructed', $proxy->describe());
    }

    public function testAVarExporterLazyObjectIsInitialized(): void
    {
        $lazyObject = new class implements LazyObjectInterface {
            private bool $initialized = false;

            public function isLazyObjectInitialized(bool $partial = false): bool
            {
                return $this->initialized;
            }

            public function initializeLazyObject(): object
            {
                $this->initialized = true;

                return $this;
            }

            public function resetLazyObject(): bool
            {
                $this->initialized = false;

                return true;
            }
        };

        self::assertTrue(LazyObjects::isUninitialized($lazyObject));

        LazyObjects::initialize($lazyObject);

        self::assertFalse(LazyObjects::isUninitialized($lazyObject));
    }
}
