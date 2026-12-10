<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjectMemory;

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
}
