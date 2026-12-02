<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

/**
 * What HookedPropertyProxyTest calls on the class it declares - which it has to declare at run time, since
 * the class uses PHP 8.4 syntax and the static analysis runs on PHP 8.3 as well.
 */
interface ItemsHolder
{
    /**
     * @return list<string>
     */
    public function items(): array;
}
