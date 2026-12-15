<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

/**
 * A service with a destructor of its own, as Monolog's StreamHandler and Symfony's cache adapters have: its proxy
 * forwards __destruct() like any other method.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal
class DestructibleHolder
{
    private int $destructions = 0;

    public function __destruct()
    {
        $this->destructions++;
    }

    public function destructions(): int
    {
        return $this->destructions;
    }
}
