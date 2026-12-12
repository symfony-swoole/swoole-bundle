<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\UnsetProperties;

/**
 * PHP refuses to unset a property that has hooks, so what a proxy unsets leaves them out. A class with a
 * hooked property is proxied in HookedPropertyProxyTest.
 */
#[CoversClass(UnsetProperties::class)]
final class UnsetPropertiesTest extends TestCase
{
    public function testAHookedPropertyHasHooks(): void
    {
        self::assertTrue(UnsetProperties::hasHooks(new ReflectionProperty(HookedPropertyHolder::class, 'items')));
    }

    public function testAPlainPropertyHasNoHooks(): void
    {
        self::assertFalse(UnsetProperties::hasHooks(new ReflectionProperty(HookedPropertyHolder::class, 'store')));
    }

    public function testEveryInstancePropertyOfAClassWithoutHooksIsUnset(): void
    {
        $snippet = UnsetProperties::generateSnippet(
            new ReflectionClass(UnsetPropertiesFixture::class),
            'instance',
        );

        self::assertStringContainsString('unset($instance->visible, $instance->inherited);', $snippet);
        // a private property can only be unset from the class that declares it
        self::assertStringContainsString('unset($instance->secret);', $snippet);
    }

    public function testAClassWithNoPropertiesHasNothingToUnset(): void
    {
        self::assertSame('', UnsetProperties::generateSnippet(new ReflectionClass(stdClass::class), 'instance'));
    }
}
