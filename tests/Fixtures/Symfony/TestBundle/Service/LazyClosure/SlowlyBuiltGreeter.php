<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyClosure;

/**
 * The service behind a lazy closure, built slowly enough for the coroutine building it to yield.
 *
 * Under the coroutine hooks usleep() suspends only the coroutine building this service, and the other
 * coroutines go on - which is when one of them calls the lazy closure that is still being initialized.
 * In an application the yield comes from the container mutex or from I/O in a constructor; here it is
 * made certain.
 */
final class SlowlyBuiltGreeter
{
    public const string GREETING = 'Hello from the lazily built greeter.';

    private const int BUILD_MICROSECONDS = 300_000;

    public function __construct()
    {
        usleep(self::BUILD_MICROSECONDS);
    }

    public function greet(): string
    {
        return self::GREETING;
    }
}
