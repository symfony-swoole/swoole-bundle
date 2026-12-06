<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

/**
 * Not final: it is reflected on, with its child, for the properties they declare.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal
class UnsetPropertiesFixtureParent
{
    protected string $inherited = 'parent';

    public function inherited(): string
    {
        return $this->inherited;
    }
}
