<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyClosure;

/**
 * A single-method interface, which is what Symfony needs to hand out a lazy closure as an adapter: an
 * anonymous class implementing it, whose one method builds the target service on its first call.
 */
interface Greeter
{
    public function greet(): string;
}
