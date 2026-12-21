<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\NoAutowiring;

use Doctrine\Persistence\Proxy;
use Override;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Entity\Test;

/**
 * Stands in for a Doctrine proxy class of the Test entity: the registry has to look up the entity behind it. Test
 * is final to everything but its proxies.
 *
 * @template-implements Proxy<Test>
 */
final class TestEntityProxy extends Test implements Proxy // @phpstan-ignore class.extendsFinalByPhpDoc
{
    #[Override]
    public function __load(): void {}

    #[Override]
    public function __isInitialized(): bool
    {
        return true;
    }
}
