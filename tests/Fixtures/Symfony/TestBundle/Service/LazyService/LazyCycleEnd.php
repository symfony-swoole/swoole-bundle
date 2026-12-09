<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService;

/**
 * The other end of the circular reference {@see LazyCycleStart} begins, a service that is not lazy.
 */
final readonly class LazyCycleEnd
{
    public function __construct(public LazyCycleStart $start) {}
}
