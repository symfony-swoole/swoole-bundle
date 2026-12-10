<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

/**
 * What {@see LazyObjectMemory} makes a lazy proxy of, to check how PHP keeps one. It needs a property: PHP
 * does not make an object without properties lazy at all.
 *
 * @internal
 */
final readonly class LazyObjectLayoutProbe
{
    public function __construct(private int $value = 0) {}

    public function value(): int
    {
        return $this->value;
    }
}
