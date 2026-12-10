<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyGhost;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeVarExporterLazyGhost;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeVarExporterLazyProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\LazyObjectCodeRewriter;

#[CoversClass(LazyObjectCodeRewriter::class)]
final class LazyObjectCodeRewriterTest extends TestCase
{
    private const string GHOST_INITIALIZER = 'static function ($proxy) use ($container) {'
        . ' static::do($container, $proxy); }';

    private const string PROXY_FACTORY = 'static fn () => static::do($container, false)';

    public function testSymfonysGeneratedGhostIsRewritten(): void
    {
        $generated = "return \$container->privates['foo'] = new \\ReflectionClass('App\\Foo')"
            . '->newLazyGhost(' . self::GHOST_INITIALIZER . ');';

        $rewritten = LazyObjectCodeRewriter::rewrite($generated);

        self::assertSame(
            "return \$container->privates['foo'] = \\" . CoroutineSafeLazyGhost::class
                . "::create('App\\Foo', " . self::GHOST_INITIALIZER . ');',
            $rewritten,
        );
        self::assertTrue(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($generated));
        self::assertTrue(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($rewritten));
    }

    public function testSymfonysGeneratedProxyOfAFactoryIsRewritten(): void
    {
        $generated = "return \$container->privates['foo'] = new \\ReflectionClass('App\\Foo')"
            . '->newLazyProxy(' . self::PROXY_FACTORY . ');';

        $rewritten = LazyObjectCodeRewriter::rewrite($generated);

        self::assertSame(
            "return \$container->privates['foo'] = \\" . CoroutineSafeLazyProxy::class
                . "::create('App\\Foo', " . self::PROXY_FACTORY . ');',
            $rewritten,
        );
        self::assertTrue(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($generated));
    }

    /**
     * Symfony 7.4 puts the reflector in parentheses, 8 does not.
     */
    public function testTheReflectorInParenthesesIsRewrittenAsWell(): void
    {
        $generated = "return (new \\ReflectionClass('App\\Foo'))->newLazyGhost(" . self::GHOST_INITIALIZER . ');';

        self::assertSame(
            'return \\' . CoroutineSafeLazyGhost::class . "::create('App\\Foo', " . self::GHOST_INITIALIZER . ');',
            LazyObjectCodeRewriter::rewrite($generated),
        );
    }

    public function testVarExportersGhostIsRewritten(): void
    {
        $generated = "return \$container->privates['foo'] = \$container->createProxy('FooGhost1a2b3c4', "
            . 'static fn () => \\FooGhost1a2b3c4::createLazyGhost('
            . 'static fn ($proxy) => self::do($container, $proxy)));';

        self::assertSame(
            "return \$container->privates['foo'] = \$container->createProxy('FooGhost1a2b3c4', "
                . 'static fn () => \\' . CoroutineSafeVarExporterLazyGhost::class
                . "::create('FooGhost1a2b3c4', static fn (\$proxy) => self::do(\$container, \$proxy)));",
            LazyObjectCodeRewriter::rewrite($generated),
        );
        self::assertTrue(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($generated));
    }

    public function testVarExportersProxyIsRewritten(): void
    {
        $generated = "return \$container->privates['foo'] = \$container->createProxy('FooProxy1a2b3c4', "
            . 'static fn () => \\FooProxy1a2b3c4::createLazyProxy(' . self::PROXY_FACTORY . '));';

        self::assertSame(
            "return \$container->privates['foo'] = \$container->createProxy('FooProxy1a2b3c4', "
                . 'static fn () => \\' . CoroutineSafeVarExporterLazyProxy::class
                . "::create('FooProxy1a2b3c4', " . self::PROXY_FACTORY . '));',
            LazyObjectCodeRewriter::rewrite($generated),
        );
        self::assertTrue(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($generated));
    }

    /**
     * Such a factory is left to what the bundle does with any lazy object it does not know: initialize it as
     * soon as it is made.
     */
    public function testALazyObjectMadeInAnotherWayIsNotTakenForASafeOne(): void
    {
        $generated = "return \$container->privates['foo'] = \$reflector->newLazyGhost(\$initializer);";

        self::assertSame($generated, LazyObjectCodeRewriter::rewrite($generated));
        self::assertFalse(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($generated));
    }

    public function testCodeWithoutALazyObjectIsLeftAlone(): void
    {
        $generated = "return \$container->privates['foo'] = new \\App\\Foo();";

        self::assertSame($generated, LazyObjectCodeRewriter::rewrite($generated));
        self::assertFalse(LazyObjectCodeRewriter::makesOnlySafeLazyObjects($generated));
    }
}
