<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService;

use Symfony\Component\DependencyInjection\Attribute\Lazy;

/**
 * One end of a circular reference between constructors, which only a lazy service makes possible: the
 * container hands this one out before it is constructed, so that the other end can be built with it.
 */
#[Lazy]
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class LazyCycleStart
{
    public function __construct(public readonly LazyCycleEnd $end) {}
}
