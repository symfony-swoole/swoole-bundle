<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

/**
 * A class with a property of each visibility the proxy has to unset, one of them inherited.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal
class UnsetPropertiesFixture extends UnsetPropertiesFixtureParent
{
    protected string $visible = 'child';

    private string $secret = 'private';

    public function visible(): string
    {
        return $this->visible;
    }

    public function secret(): string
    {
        return $this->secret;
    }
}
