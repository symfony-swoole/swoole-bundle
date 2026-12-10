<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost;

/**
 * What a lazy proxy of {@see Service} by its interface forwards.
 */
interface Describable
{
    public function describe(): string;
}
