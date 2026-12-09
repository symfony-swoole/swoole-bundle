<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\UnsetProperties;

/**
 * PHP refuses to unset a property that has hooks, so what a proxy unsets leaves them out. Hooks are PHP 8.4
 * syntax and ReflectionProperty::hasHooks() is 8.4 too: what asks is tested here with stand-ins that answer
 * as a property would, and a class with a real hooked property is proxied in HookedPropertyProxyTest.
 */
#[CoversClass(UnsetProperties::class)]
final class UnsetPropertiesTest extends TestCase
{
    public function testAPropertyThatSaysItHasHooksHasThem(): void
    {
        self::assertTrue(UnsetProperties::hasHooks(new class {
            public function hasHooks(): bool
            {
                return true;
            }
        }));
    }

    public function testAPropertyThatSaysItHasNoHooksHasNone(): void
    {
        self::assertFalse(UnsetProperties::hasHooks(new class {
            public function hasHooks(): bool
            {
                return false;
            }
        }));
    }

    /**
     * What every ReflectionProperty is before PHP 8.4: there is nobody to ask, and nothing could have hooks.
     */
    public function testAPropertyThatCannotBeAskedHasNoHooks(): void
    {
        self::assertFalse(UnsetProperties::hasHooks(new stdClass()));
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
