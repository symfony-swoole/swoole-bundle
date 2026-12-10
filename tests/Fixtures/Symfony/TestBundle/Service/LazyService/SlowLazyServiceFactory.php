<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService;

/**
 * A factory that yields before it returns the service, as one doing I/O would. Under the coroutine hooks
 * usleep() suspends only the coroutine calling the factory, and the others go on - which is when one of them
 * touches the same lazy proxy.
 */
final class SlowLazyServiceFactory
{
    private const int CONSTRUCTION_MICROSECONDS = 300_000;

    public static function create(): FactoryBuiltLazyService
    {
        usleep(self::CONSTRUCTION_MICROSECONDS);

        return new FactoryBuiltLazyService(FactoryBuiltLazyService::GREETING);
    }
}
