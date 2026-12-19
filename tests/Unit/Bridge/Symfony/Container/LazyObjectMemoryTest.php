<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjectMemory;
use ZEngine\Core;

#[CoversClass(LazyObjectMemory::class)]
final class LazyObjectMemoryTest extends TestCase
{
    /**
     * The lazy ghosts decide by this count whether a constructor kept the instance it ran on. One reference
     * too few, and an instance kept exactly once is taken for one nothing kept.
     */
    public function testItCountsEveryReferenceToAnObjectButItsOwn(): void
    {
        LazyObjectMemory::warmUp();
        $object = new stdClass();
        $holders = [];

        self::assertSame(1, LazyObjectMemory::referenceCount($object));

        for ($held = 2; $held <= 4; ++$held) {
            $holders[] = $object;

            self::assertSame($held, LazyObjectMemory::referenceCount($object));
        }

        $bound = fn(): object => $this;
        $closure = $bound->bindTo($object);
        self::assertSame(5, LazyObjectMemory::referenceCount($object));

        unset($closure, $holders);
        self::assertSame(1, LazyObjectMemory::referenceCount($object));
    }

    /**
     * z-engine booted from Composer's autoloader is left as it is: booting it again writes every static of its
     * Core anew, and the first lazy object of a process is made in a coroutine, which then owns them all - so
     * z-engine's shutdown function, outside any coroutine, wrote what a suspended coroutine owned. Its executor
     * is made new by every boot, so the same one after a warm-up is a boot that did not happen.
     */
    public function testItLeavesABootedZEngineAsItIs(): void
    {
        self::assertTrue(Core::isInitialized());
        $executor = Core::$executor;
        new ReflectionProperty(LazyObjectMemory::class, 'warm')->setValue(null, false);

        LazyObjectMemory::warmUp();

        self::assertSame($executor, Core::$executor);
    }
}
